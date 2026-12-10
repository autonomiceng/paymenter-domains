<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, Operations, OperationEvent, OperationSchema, OperationWriter};
use Paymenter\Extensions\Servers\Domains\Services\{InvoiceMoney, PricingRule};

/**
 * The one place tests write and read an operation's money facts. Builders take facts: the Credit owner, each payment's share
 * (payment id => minor), the AE allocations, a lost dispute's amounts. They write what production writes: the return_to field,
 * Domains credit rows under creditKey(), and the money decision rows. Readers give the facts back from the invoice money
 * record. A check that something stayed unchanged compares stored() or evidence() before and after, never the facts.
 * Builders do no money arithmetic beyond a card return's local share. A test that injects a fault names it here, stores it
 * with forge() and puts the saved value back with restore(). AE allocations stay with the test's gateway fixture.
 */
final class MoneyFacts
{
    /** An account credit return of $paid into Credit $credit, posted at $at. A $minor other than the shares' sum is a deliberate
     * mismatch. With no shares only the destination is written. */
    public static function credit(?int $credit, array $paid, ?string $at = null, ?int $minor = null): array
    {
        return ['to' => 'account_credit', 'minor' => $minor ?? array_sum($paid), 'credit' => $credit, 'paid' => $paid, 'allocations' => [], 'at' => $at];
    }

    /** A return to the original payment: the AE allocations (held by the gateway fixture) and every payment's share. The share
     * no allocation covers is the local bridge credit. */
    public static function card(array $allocations, array $paid, ?int $credit = null, ?string $at = null): array
    {
        return ['to' => 'original_payment', 'minor' => array_sum($paid), 'credit' => $credit, 'paid' => $paid, 'allocations' => $allocations, 'at' => $at];
    }

    /** A recorded dispute loss on one payment: what was lost and owed, the credit removed at $at, and the Credit it came from. */
    public static function loss(string $dispute, int $payment, int $lost, int $owed, int $removed, ?int $credit, string $at, int $increment = 0): array
    {
        return ['dispute' => $dispute, 'increment' => $increment, 'payment' => $payment, 'lost' => $lost, 'owed' => $owed, 'removed' => $removed, 'credit' => $credit, 'at' => $at];
    }

    /** The id of the owner's USD Credit, created with a zero balance when there is none. */
    public static function creditOf(Operation $op): int
    {
        return (int) \App\Models\Credit::firstOrCreate(['user_id' => $op->domain->user_id, 'currency_code' => 'USD'], ['amount' => '0.00'])->id;
    }

    /** Retain a return built above as the operation's first return: its destination and its signed native credit row. */
    public static function retain(Operation $op, array $return): void
    {
        Operations::apply($op->refresh(), OperationEvent::Note, ['return_to' => $return['to']]);
        self::post($op, 'refund', $return);
    }

    /** Record later returns built by credit(), after any already recorded. */
    public static function retainLate(Operation $op, array ...$returns): void
    {
        if ($op->refresh()->return_to === null) { Operations::apply($op, OperationEvent::Note, ['return_to' => 'late']); }
        foreach ($returns as $return) { self::post($op, 'late:'.self::rows($op)->where('transaction_id', 'like', self::prefix($op).'late:%')->count(), $return); }
    }

    /** Write the return destination alone past the model guards; the caller holds any rows and AE allocations behind it. */
    public static function retainQuietly(Operation $op, string $to): void
    {
        DB::table('domains_operations')->where('id', $op->id)->update(['return_to' => $to]);
    }

    /** Record dispute losses built by loss(): each assessment row and the credit it removed. */
    public static function hold(Operation $op, array ...$losses): void
    {
        foreach ($losses as $h) {
            DB::transaction(static fn () => OperationWriter::at(new \DateTimeImmutable($h['at']))->recordMoneyDecision((int) $op->id, OperationWriter::DISPUTE_ASSESSMENT,
                $h['increment'].':'.$h['dispute'], ['dispute' => $h['dispute'], 'increment' => $h['increment'], 'payment' => $h['payment'], 'lost' => $h['lost'], 'owed' => $h['owed']]));
            if ($h['removed'] > 0) { self::row($op, self::recovery($h['dispute'], $h['increment']), $h['removed'], [$h['payment'] => $h['removed']], $h['credit'], $h['at']); }
        }
    }

    /** Record staff user $actor's close authority for a return, with its reason, through the production writer. */
    public static function authorize(Operation $op, int $actor, string $reason): void
    {
        $authority = ['actor_id' => $actor, 'reason' => $reason, 'operation_key' => $op->refresh()->operation_key, 'generation' => $op->authority_generation];
        DB::transaction(static fn () => OperationWriter::at(new \DateTimeImmutable())->recordCloseAuthority((int) $op->id, $authority));
    }

    /** One operation's money facts for the pure invoice record: its return destination and the decisions of its losses. */
    public static function peer(int $id, ?array $return, array $losses = []): array
    {
        return ['id' => $id, 'return_to' => $return['to'] ?? null, 'decisions' => array_map(static fn (array $h) => ['operation_id' => $id, 'kind' => OperationWriter::DISPUTE_ASSESSMENT]
            + array_intersect_key($h, array_flip(['dispute', 'increment', 'payment', 'lost', 'owed'])), $losses)];
    }

    /** A stored operation's money facts for the pure invoice record. */
    public static function peerOf(Operation $op): array
    {
        return ['id' => (int) $op->id, 'return_to' => $op->return_to, 'decisions' => OperationAttempts::moneyDecisions([(int) $op->id])];
    }

    /** Attributes of an operation that recorded no return. */
    public static function blank(): array { return ['return_to' => null]; }

    /** The first return as facts, or null. */
    public static function returnOf(Operation $op): ?array
    {
        foreach (self::returns($op) as $plan) { if ($plan['increment'] === 'refund') { return self::facts($op, $plan); } }
        return null;
    }

    /** @return list<array> each later return as facts: numbered credits in order, then the closed receipt return */
    public static function lateReturns(Operation $op): array
    {
        return array_values(array_map(fn ($plan) => self::facts($op, $plan), array_filter(self::returns($op), fn ($plan) => $plan['increment'] !== 'refund')));
    }

    /** @return list<array> each recorded dispute loss: dispute, increment, payment, lost, owed, removed, remainder, credit */
    public static function losses(Operation $op): array
    {
        $mine = array_filter(self::money($op)['assessments'] ?? [], fn ($h) => $h['operation_id'] === (int) $op->id);
        return array_values(array_map(static fn (array $h) => ['dispute' => $h['dispute'], 'increment' => $h['increment'], 'payment' => $h['payment'], 'lost' => $h['lost'],
            'owed' => $h['owed'], 'removed' => $h['removed'], 'remainder' => $h['owed'] - $h['removed'], 'credit' => $h['credit']], $mine));
    }

    /** @return array<string, array{minor:int, credit:?int}> each released allocation key with the credit that replaced it */
    public static function released(Operation $op): array
    {
        return array_map(static fn (array $r) => ['minor' => $r['minor'], 'credit' => $r['credit_id']], self::money($op)['released'][$op->id] ?? []);
    }

    /** The returns as facts under their own keys, for before and after comparisons. */
    public static function returnRecords(Operation $op): array
    {
        return array_filter(['refund' => self::returnOf($op), 'late_credits' => self::lateReturns($op)]);
    }

    /** Everything stored for this operation's money, exactly: the return field, its Domains credit rows and decision rows. */
    public static function stored(Operation $op): array
    {
        return ['return_to' => DB::table('domains_operations')->where('id', $op->id)->value('return_to'),
            'rows' => self::rows($op)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'decisions' => self::decisions($op)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()];
    }

    /** stored() with this instance's return field, so an unsaved copy compares as itself. */
    public static function evidence(Operation $op): array { return ['return_to' => $op->return_to] + self::stored($op); }

    /** Put back what stored() saved; null clears every money fact of the operation. */
    public static function restore(Operation $op, ?array $stored): void
    {
        DB::table('domains_operations')->where('id', $op->id)->update(['return_to' => $stored['return_to'] ?? null]);
        self::rows($op)->delete();
        self::decisions($op)->delete();
        if ($stored !== null) { DB::table('invoice_transactions')->insert($stored['rows']); DB::table(OperationSchema::EVIDENCE)->insert($stored['decisions']); }
    }

    /**
     * Store a named fault past the model guards. Field faults are described in changes(). Row faults: 'late-removed' (the later
     * credits deleted), 'late-credit-owner' (the first later credit names Credit $value), 'late-payment' (its shares become $value),
     * 'late-amount' (its amount becomes $value minor), 'return-amount' (the first return's credit row amount becomes $value minor),
     * 'released-credit' (the release of allocation $value[0] records $value[1] minor), 'released-owner' (its credit row names
     * Credit $value[1]) and 'evidence-cleared' (no money fact at all).
     */
    public static function forge(Operation $op, string $fault, mixed $value = null): void
    {
        $late = self::rows($op)->where('transaction_id', 'like', self::prefix($op).'late:0:%');
        $rekey = static function ($rows, ?int $credit = null, ?array $split = null, ?int $minor = null) use ($op): void {
            $row = $rows->sole();[, $increment, $was, $shares] = InvoiceMoney::creditParts($row->transaction_id);
            $minor ??= $split === null ? null : array_sum($split);
            DB::table('invoice_transactions')->where('id', $row->id)->update(['transaction_id' => self::creditKey((int) $op->id, $increment, $credit ?? $was, $split ?? $shares)]
                + ($minor === null ? [] : ['amount' => PricingRule::decimal(PricingRule::minor($row->amount) < 0 ? -$minor : $minor)]));
        };
        match ($fault) {
            'late-removed' => $late->delete(),
            'late-credit-owner' => $rekey($late, credit: $value),
            'late-payment' => $rekey($late, split: $value),
            'late-amount' => $rekey($late, minor: $value),
            'return-amount' => $rekey(self::rows($op)->where('transaction_id', 'like', self::prefix($op).'refund:%'), minor: $value),
            'released-credit' => self::decide($op, $value[0], $value[1]),
            'released-owner' => $rekey(self::rows($op)->where('transaction_id', 'like', self::prefix($op).'void:'.hash('sha256', $value[0]).':%'), credit: $value[1]),
            'evidence-cleared' => self::restore($op, null),
            default => DB::table('domains_operations')->where('id', $op->id)->update(self::changes($op, $fault, $value)),
        };
    }

    /** An in-memory copy holding a named field fault; nothing is stored. */
    public static function forged(Operation $op, string $fault, mixed $value = null): Operation
    {
        return (clone $op)->forceFill(self::changes($op, $fault, $value));
    }

    /**
     * The return field change for a named fault, for an update through the model or for forge(): 'unknown-record' and
     * 'unreadable' (a value no reader accepts), 'return-destination' (the field becomes $value), 'return-marker' (account credit
     * with no money behind it) and 'return-null', 'return-cleared' or 'evidence-cleared' (the field cleared beside the rest of the record).
     */
    public static function changes(Operation $op, string $fault, mixed $value = null): array
    {
        return ['return_to' => match ($fault) {
            'unknown-record' => 'unproved',
            'unreadable' => 'unreadable',
            'return-destination' => $value,
            'return-marker' => 'account_credit',
            'return-null', 'return-cleared', 'evidence-cleared' => null,
        }];
    }

    /** Attributes of an operation copy whose first return is $return (built above; null for none), with later returns. */
    public static function returned(?array $return, bool $late = false): array
    {
        return ['return_to' => $return['to'] ?? ($late ? 'late' : null)];
    }

    /** The staff user who authorized the return, or null. */
    public static function actorOf(Operation $op): ?int { return $op->closeAuthority()['actor_id'] ?? null; }

    /** The staff reason that authorized a return: null with no authorization, '' for one with no reason. */
    public static function authorization(Operation $op): ?string
    {
        $a = $op->closeAuthority();
        return $a === null ? null : (string) ($a['reason'] ?? '');
    }

    /** The unpaid line debt a return waived and the credit note that records it. */
    public static function waiver(Operation $op): array
    {
        $note = $op->waiver_note_id === null ? null : \App\Models\AdjustmentNote::find($op->waiver_note_id);
        return ['minor' => $note === null ? null : -PricingRule::minor($note->amount), 'note' => $op->waiver_note_id];
    }

    /** The native key of a Domains account credit movement for $increment ('refund', 'late:N', 'void:...' or 'recovery:...'). */
    public static function creditKey(int $op, string $increment, int $credit, array $split): string
    {
        return InvoiceMoney::creditKey($op, $increment, $credit, $split);
    }

    /** The increment of the credit a lost dispute removed, for creditKey() and the native row helpers. */
    public static function recovery(string $dispute, int $increment = 0): string
    {
        return 'recovery:'.hash('sha256', $increment.':'.$dispute);
    }

    /** The native account credit movements Domains posted on an invoice. */
    public static function creditRows(\App\Models\Invoice $invoice)
    {
        return $invoice->transactions()->where('transaction_id', 'like', 'domains-credit:%');
    }

    /** Write one signed Domains credit row of $minor for $split into Credit $credit (the owner's USD Credit when null). */
    public static function row(Operation $op, string $increment, int $minor, array $split, ?int $credit = null, ?string $at = null): int
    {
        $credit ??= self::creditOf($op);$at = $at === null ? now() : \Illuminate\Support\Carbon::parse($at);
        DB::table('invoice_transactions')->insert(['invoice_id' => $op->invoice_id, 'transaction_id' => self::creditKey((int) $op->id, $increment, $credit, $split),
            'amount' => PricingRule::decimal($minor), 'is_credit_transaction' => true, 'fee' => 0, 'status' => 'succeeded', 'created_at' => $at, 'updated_at' => $at]);
        return $credit;
    }

    /** The local share of a return: each payment's share less its card allocations, posted as one negative row. */
    private static function post(Operation $op, string $increment, array $return): void
    {
        $split = $return['paid'];
        foreach ($return['allocations'] as $a) { $split[$a['transaction_id']] -= $a['amount_minor']; }
        if ($split = array_filter($split)) { self::row($op, $increment, -($return['minor'] - array_sum(array_column($return['allocations'], 'amount_minor'))), $split, $return['credit'], $return['at']); }
    }

    private static function decide(Operation $op, string $allocation, int $minor): void
    {
        $row = self::decisions($op)->where('kind', OperationWriter::VOID_RELEASE)->get()
            ->first(fn ($r) => json_decode(Crypt::decryptString($r->evidence), true)['allocation'] === $allocation);
        DB::table(OperationSchema::EVIDENCE)->where('id', $row->id)->update(['evidence' => Crypt::encryptString(json_encode(['allocation' => $allocation, 'minor' => $minor]))]);
    }

    private static function money(Operation $op): ?array
    {
        return $op->return_to === null || $op->invoice_id === null ? null : InvoiceMoney::project((int) $op->invoice_id);
    }

    private static function returns(Operation $op): array
    {
        $money = self::money($op);
        return $money === null ? [] : ReceiptReturns::returns($op, $money);
    }

    private static function prefix(Operation $op): string { return 'domains-credit:'.$op->id.':'; }

    private static function rows(Operation $op) { return DB::table('invoice_transactions')->where('transaction_id', 'like', self::prefix($op).'%'); }

    private static function decisions(Operation $op)
    {
        return DB::table(OperationSchema::EVIDENCE)->where('operation_id', $op->id)->whereIn('kind', OperationWriter::MONEY_DECISIONS);
    }

    private static function facts(Operation $op, array $plan): array
    {
        $at = self::rows($op)->where('transaction_id', 'like', self::prefix($op).$plan['increment'].':%')->value('created_at');
        return ['to' => $plan['to'], 'minor' => PricingRule::minor($plan['amount']), 'currency' => 'USD', 'credit' => $plan['credit_id'],
            'paid' => array_column($plan['payments'], 'amount_minor', 'id'), 'allocations' => $plan['allocations'], 'bridge' => $plan['bridge_minor'],
            'at' => $at === null ? null : \Illuminate\Support\Carbon::parse($at)->format(DATE_ATOM)];
    }
}
