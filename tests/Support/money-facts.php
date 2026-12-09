<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{Operations, OperationEvent, OperationWriter};
use Paymenter\Extensions\Servers\Domains\Services\{InvoiceMoney, PricingRule};

/**
 * The one place tests write and read an operation's retained money facts. Builders take facts: the Credit owner, each
 * payment's share (payment id => minor), the AE allocations, a lost dispute's amounts. They write today's stored form, and
 * readers give the same facts back, refusing a record that repeats a payment. A check that something stayed unchanged compares
 * the exact record instead: evidence() or returnRecords(), never the facts. Snapshots return stored containers unchanged, never
 * merged, renumbered or defaulted. An exact shape check with no snapshot here stays on the stored record until the money cut
 * replaces it. Builders do no money arithmetic: the expected
 * native credit split is given. A test that injects a fault names it here, stores it past the model guards with forge() and
 * puts the saved value back with restore(). Native rows are found through creditKey() and creditRows().
 * Otherwise tests read and write the stored money evidence through this class only.
 */
final class MoneyFacts
{
    /** An account credit return of $paid into Credit $credit. A $minor other than the shares' sum is a deliberate mismatch.
     * $bridge names why account credit replaced a return to the original payment. */
    public static function credit(?int $credit, array $paid, ?string $at = null, ?int $minor = null, ?string $bridge = null): array
    {
        return ['to' => 'account_credit', 'amount' => PricingRule::decimal($minor ?? array_sum($paid)), 'currency' => 'USD', 'credit_id' => $credit,
            'payments' => self::shares($paid)] + ($at === null ? [] : ['at' => $at]) + ($bridge === null ? [] : ['bridge_reason' => $bridge]);
    }

    /** A return to the original payment: the AE allocations, every payment's share and the local bridge credit. */
    public static function card(array $allocations, array $paid, int $bridge = 0, ?int $credit = null, ?string $at = null): array
    {
        return ['to' => 'original_payment', 'amount' => PricingRule::decimal(array_sum($paid)), 'currency' => 'USD', 'credit_id' => $credit,
            'payments' => self::shares($paid), 'allocations' => $allocations, 'bridge_minor' => $bridge] + ($at === null ? [] : ['at' => $at]);
    }

    /** An account credit marker with no amount or payment shares, as an early writer left it. */
    public static function marker(): array { return ['to' => 'account_credit']; }

    /** A recorded dispute loss on one payment: what was lost and owed, the credit removed, and the rest still to repay. */
    public static function loss(string $dispute, int|string $payment, int $lost, int $owed, int $removed, ?int $credit, string $at, int $increment = 0): array
    {
        return ['dispute_id' => $dispute, 'increment' => $increment, 'payment_id' => $payment, 'lost_minor' => $lost,
            'owed_minor' => $owed, 'removed_minor' => $removed, 'remainder_minor' => $owed - $removed, 'credit_id' => $credit, 'at' => $at];
    }

    /** The id of the owner's USD Credit, created with a zero balance when there is none. */
    public static function creditOf(Operation $op): int
    {
        return (int) \App\Models\Credit::firstOrCreate(['user_id' => $op->domain->user_id, 'currency_code' => 'USD'], ['amount' => '0.00'])->id;
    }

    /** Retain a return built above as the operation's refund. $native (payment id => minor) also writes the signed native credit
     * the test expects for it, into the return's Credit. */
    public static function retain(Operation $op, array $return, ?array $native = null): void
    {
        Operations::apply($op, OperationEvent::Note, ['funding' => [...$op->refresh()->receiptFunding(), 'refund' => $return]]);
        if ($native !== null) { MoneyReceiptGateway::local($op, 'refund', -array_sum($native), $native, $return['credit_id']); }
    }

    /** Record dispute losses built by loss(), after any already recorded. */
    public static function hold(Operation $op, array ...$losses): void
    {
        $f = $op->refresh()->receiptFunding();
        Operations::apply($op, OperationEvent::Note, ['funding' => [...$f, 'dispute_holds' => [...($f['dispute_holds'] ?? []), ...$losses]]]);
    }

    /** Record staff user $actor's close authority for a return, with its reason, through the production writer. */
    public static function authorize(Operation $op, int $actor, string $reason): void
    {
        $authority = ['actor_id' => $actor, 'reason' => $reason, 'operation_key' => $op->refresh()->operation_key, 'generation' => $op->authority_generation];
        DB::transaction(static fn () => OperationWriter::at(new \DateTimeImmutable())->recordCloseAuthority((int) $op->id, $authority));
    }

    /** One operation's money for the pure invoice record: its return and recorded losses. */
    public static function peer(int $id, ?array $return, array $losses = []): array
    {
        return ['id' => $id, 'funding' => array_filter(['refund' => $return, 'dispute_holds' => $losses])];
    }

    /** A stored operation's money for the pure invoice record. */
    public static function peerOf(Operation $op): array { return ['id' => (int) $op->id, 'funding' => $op->receiptFunding()]; }

    /** A return whose amount cannot be read, for the pure record. */
    public static function unreadableReturn(): array { return ['amount' => 'unreadable']; }

    /** Attributes of an operation copy that carries no money record at all. */
    public static function none(): array { return ['funding' => null]; }

    /** Attributes of an operation whose money record is stored and empty. */
    public static function blank(): array { return ['funding' => []]; }

    /** The first retained return as facts, or null. */
    public static function returnOf(Operation $op): ?array
    {
        $plan = $op->receiptFunding()['refund'] ?? null;
        return $plan === null ? null : self::facts($plan);
    }

    /** @return list<array> each later return as facts */
    public static function lateReturns(Operation $op): array
    {
        return array_map(self::facts(...), $op->receiptFunding()['late_credits'] ?? []);
    }

    /** @return list<array> each recorded dispute loss: dispute, increment, payment, lost, owed, removed, remainder, credit */
    public static function losses(Operation $op): array
    {
        return array_map(static fn (array $h) => ['dispute' => $h['dispute_id'], 'increment' => $h['increment'] ?? 0, 'payment' => $h['payment_id'],
            'lost' => $h['lost_minor'] ?? null, 'owed' => $h['owed_minor'] ?? null, 'removed' => $h['removed_minor'], 'remainder' => $h['remainder_minor'] ?? null,
            'credit' => $h['credit_id']], $op->receiptFunding()['dispute_holds'] ?? []);
    }

    /** @return array<string, array{minor:int, credit:?int}> each released allocation key with the credit that replaced it */
    public static function released(Operation $op): array
    {
        return array_map(static fn (array $r) => ['minor' => $r['credit_minor'], 'credit' => $r['credit_id'] ?? null], $op->receiptFunding()['released'] ?? []);
    }

    /** The whole record of this instance as the model reads it, for before and after
     * comparisons; read no further into it. */
    public static function evidence(Operation $op): array { return $op->funding ?? []; }

    /** The stored refund and later returns, unchanged and under their own keys, for before and after comparisons; read no
     * further into it. */
    public static function returnRecords(Operation $op): array
    {
        return array_intersect_key($op->receiptFunding(), ['refund' => true, 'late_credits' => true]);
    }

    /** The stored value, to put back with restore() after a forged fault. */
    public static function stored(Operation $op): ?string
    {
        return DB::table('domains_operations')->where('id', $op->id)->value('funding');
    }

    public static function restore(Operation $op, ?string $stored): void
    {
        DB::table('domains_operations')->where('id', $op->id)->update(['funding' => $stored]);
    }

    /** Store a named fault past the model guards: 'unreadable' cannot be decrypted, every other fault is described in changes(). */
    public static function forge(Operation $op, string $fault, mixed $value = null): void
    {
        self::restore($op, $fault === 'unreadable' ? 'undecryptable synthetic ciphertext'
            : Crypt::encryptString(json_encode(self::changes($op->fresh(), $fault, $value)['funding'], JSON_THROW_ON_ERROR)));
    }

    /** An in-memory copy holding a named fault; nothing is stored. */
    public static function forged(Operation $op, string $fault, mixed $value = null): Operation
    {
        $copy = clone $op;
        $copy->funding = self::changes($op, $fault, $value)['funding'];
        return $copy;
    }

    /**
     * The attribute change for a named fault, for an update through the model or for forge(). Faults: 'unknown-record' (an unrecognized
     * record), 'return-destination' (the refund goes to $value), 'return-marker' (a refund with no amounts), 'return-null' (a null
     * refund beside the rest of the record), 'late-removed' (the later returns removed), 'return-cleared',
     * 'adjustments-empty' (the only record), 'late-credit-owner'
     * (the first late return names Credit $value), 'late-payment' (its shares become $value), 'late-amount' (its total becomes
     * $value minor), 'late-allocation' (its first allocation has an unreadable amount and an unobserved key), and 'late-coverage'
     * (the late history becomes one account credit of payment $value whose share cannot be read).
     */
    public static function changes(Operation $op, string $fault, mixed $value = null): array
    {
        $f = $op->receiptFunding();
        $first = $f['late_credits'][0] ?? [];
        $late = static function (array $change) use ($f, $first): array { $f['late_credits'][0] = [...$first, ...$change]; return $f; };
        return ['funding' => match ($fault) {
            'unknown-record' => [...$f, 'unproved' => []],
            'return-destination' => [...$f, 'refund' => [...($f['refund'] ?? []), 'to' => $value]],
            'return-marker' => [...$f, 'refund' => ['status' => 'credited']],
            'return-null' => [...$f, 'refund' => null],
            'late-removed' => array_diff_key($f, ['late_credits' => true]),
            'return-cleared' => ['refund' => null],
            'adjustments-empty' => ['financial_adjustments' => []],
            'late-credit-owner' => $late(['credit_id' => $value]),
            'late-payment' => $late(['amount' => PricingRule::decimal(array_sum($value)), 'payments' => self::shares($value)]),
            'late-amount' => $late(['amount' => PricingRule::decimal($value)]),
            'late-allocation' => $late(['allocations' => [[...$first['allocations'][0], 'amount_minor' => 'not-an-amount', 'key' => 'domains:closed:unobserved'],
                ...array_slice($first['allocations'], 1)]]),
            'late-coverage' => [...$f, 'late_credits' => [[...self::credit(null, [], $first['at'], 100), 'payments' => [['id' => $value, 'amount_minor' => [100]]]]]],
            default => self::damaged($f, $fault, $value),
        }];
    }

    /** Attributes of an operation copy whose retained return is $return (built above; null for none), with later returns $late. */
    public static function returned(?array $return, array $late = []): array
    {
        return ['funding' => ($return === null ? [] : ['refund' => $return]) + ($late === [] ? [] : ['late_credits' => $late])];
    }

    /** The stored column value of attributes built by returned(), for a raw bulk insert. */
    public static function storedForm(array $attributes): string
    {
        return Crypt::encryptString(json_encode($attributes['funding'], JSON_THROW_ON_ERROR));
    }

    /** Record later returns built by credit() or card(), after any already recorded. The caller posts their native rows. */
    public static function retainLate(Operation $op, array ...$returns): void
    {
        $f = $op->refresh()->receiptFunding();
        Operations::apply($op, OperationEvent::Note, ['funding' => [...$f, 'late_credits' => [...($f['late_credits'] ?? []), ...$returns]]]);
    }

    /** Replace the retained return past the model guards, as a writer that stopped after its record would leave it. */
    public static function retainQuietly(Operation $op, array $return): void
    {
        $op->refresh()->forceFill(['funding' => [...$op->receiptFunding(), 'refund' => $return]])->saveQuietly();
    }

    /** The stored form of the money record, without the separate attempt ledger. */
    public static function inlined(Operation $op): string
    {
        return Crypt::encryptString(json_encode($op->funding, JSON_THROW_ON_ERROR));
    }

    /** The staff user who closed the retained return, or null. */
    public static function actorOf(Operation $op): ?int { return $op->receiptFunding()['refund']['actor_id'] ?? null; }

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

    /** The staff payment corrections, for comparing before and after; read no further into them. */
    public static function adjustments(Operation $op): ?array { return $op->receiptFunding()['financial_adjustments'] ?? null; }

    /** Whether a pending save of $row adds a later return. */
    public static function addsLate(Operation $row): bool
    {
        return count($row->receiptFunding()['late_credits'] ?? []) > count($row->getOriginal('funding')['late_credits'] ?? []);
    }

    /** Malformed forms of a retained return every reader must refuse. damaged() also takes 'payment coverage string',
     * 'payment missing', 'payment null', 'payment share' (an unreadable share) and 'legacy' (no destination, shares or allocations). */
    public const MALFORMED = ['bridge missing', 'bridge negative', 'bridge string', 'bridge text', 'bridge unbalanced', 'allocation zero', 'allocation string',
        'allocation text', 'allocation key', 'payment coverage', 'plan amount', 'late credit amount'];

    /**
     * Faults beside changes(): 'malformed-return' and 'malformed-late' (the retained or first later return, malformed by kind
     * $value), 'released-credit' (the release of allocation $value[0] credits $value[1] minor; zero clears its Credit),
     * 'released-owner' (it names Credit $value[1]), 'evidence-cleared'
     * (no record at all), 'adjustments-cleared', 'adjustments-unknown' (the corrections beside an unknown record) and
     * 'adjustment-transaction' (the first correction names transaction $value), the last three as the only records.
     */
    private static function damaged(array $f, string $fault, mixed $value): array
    {
        $release = static function (array $change) use ($f, $value): array { $f['released'][$value[0]] = [...$f['released'][$value[0]], ...$change]; return $f; };
        return match ($fault) {
            'malformed-return' => self::malformed($f, 'refund', $f['refund'], $value),
            'malformed-late' => self::malformed($f, 'late', $f['late_credits'][0], $value),
            'released-credit' => $release(['credit_minor' => $value[1]] + ($value[1] ? [] : ['credit_id' => null])),
            'released-owner' => $release(['credit_id' => $value[1]]),
            'evidence-cleared' => [],
            'adjustments-cleared' => ['financial_adjustments' => null],
            'adjustments-unknown' => ['financial_adjustments' => $f['financial_adjustments'], 'claim' => null],
            'adjustment-transaction' => ['financial_adjustments' => [[...$f['financial_adjustments'][0], 'transaction_id' => $value],
                ...array_slice($f['financial_adjustments'], 1)]],
        };
    }

    private static function malformed(array $f, string $target, array $plan, string $kind): array
    {
        $first = $plan['allocations'][0]['amount_minor'] ?? null;
        $bridge = $plan['bridge_minor'] ?? 0;
        $allocation = static fn (array $change) => [...$plan, 'allocations' => [[...$plan['allocations'][0], ...$change], ...array_slice($plan['allocations'], 1)]];
        $unreadable = ['amount' => 'not-an-amount', 'currency' => 'USD', 'payments' => [], 'to' => 'account_credit', 'credit_id' => null, 'at' => $plan['at'] ?? null];
        $bad = match ($kind) {
            'bridge missing' => array_diff_key($plan, ['bridge_minor' => true]),
            'bridge negative' => [...$plan, 'bridge_minor' => -1],
            'bridge string' => [...$plan, 'bridge_minor' => (string) $bridge],
            'bridge text' => [...$plan, 'bridge_minor' => 'not-an-amount'],
            'bridge unbalanced' => [...$plan, 'bridge_minor' => $bridge + 1],
            'allocation zero' => [...$allocation(['amount_minor' => 0]), 'bridge_minor' => $bridge + $first],
            'allocation string' => $allocation(['amount_minor' => (string) $first]),
            'allocation text' => $allocation(['amount_minor' => 'not-an-amount']),
            'allocation key' => [...$plan, 'allocations' => [array_diff_key($plan['allocations'][0], ['key' => true])]],
            'payment coverage' => [...$plan, 'payments' => [['amount_minor' => $plan['payments'][0]['amount_minor']]]],
            'payment coverage string' => [...$plan, 'payments' => [['amount_minor' => (string) $plan['payments'][0]['amount_minor']]]],
            'payment missing' => array_diff_key($plan, ['payments' => true]),
            'payment null' => [...$plan, 'payments' => null],
            'payment share' => [...$plan, 'payments' => [['id' => $plan['payments'][0]['id'], 'amount_minor' => [100]]]],
            'plan amount' => [...$plan, 'amount' => 'not-an-amount'],
            'legacy' => array_diff_key($plan, ['payments' => true, 'to' => true, 'allocations' => true]),
            'late credit amount' => $plan,
        };
        if ($target === 'refund') { $f['refund'] = $bad; } else { $f['late_credits'][0] = $bad; }
        if ($kind === 'late credit amount') { $f['late_credits'] = [...($target === 'refund' ? [] : $f['late_credits']), $unreadable]; }
        return $f;
    }

    /** The native key of a Domains account credit movement for $increment ('refund', 'late:N' or 'recovery:...'). */
    public static function creditKey(int $op, string $increment, int $credit, array $split): string
    {
        return InvoiceMoney::transferKey($op, $increment, $credit, $split);
    }

    /** The native account credit movements Domains posted on an invoice. */
    public static function creditRows(\App\Models\Invoice $invoice)
    {
        return $invoice->transactions()->where('transaction_id', 'like', 'domains-credit:%');
    }

    private static function facts(array $plan): array
    {
        return ['to' => $plan['to'] ?? null, 'minor' => PricingRule::minor($plan['amount']), 'currency' => $plan['currency'] ?? null,
            'credit' => $plan['credit_id'] ?? null, 'paid' => self::paid($plan), 'allocations' => $plan['allocations'] ?? [],
            'bridge' => $plan['bridge_minor'] ?? null, 'at' => $plan['at'] ?? null, 'reason' => $plan['reason'] ?? null];
    }

    private static function paid(array $plan): array
    {
        $paid = array_column($plan['payments'], 'amount_minor', 'id');
        if (count($paid) !== count($plan['payments'])) { throw new LogicException('A retained return repeats a payment share.'); }
        return $paid;
    }

    private static function shares(array $paid): array
    {
        return array_map(static fn ($id, $minor) => ['id' => $id, 'amount_minor' => $minor], array_keys($paid), $paid);
    }
}
