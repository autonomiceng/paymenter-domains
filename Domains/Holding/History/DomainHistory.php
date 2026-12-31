<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\History;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use App\Models\{Invoice, User};
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\ResultReason;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeReference, ManagementEvidence, ManagementProgress, ManagementSequence};
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome;
use Paymenter\Extensions\Servers\Domains\Operations\{Authority\Operations, Reconciliation\RegistrarCheck, WriteHeld};
use Paymenter\Extensions\Servers\Domains\Presentation\{Reader, RequestStatus};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationRefusals;
use Paymenter\Extensions\Servers\Domains\Renewal\{Cycle\DomainBilling, Execution\RenewalAttempt};
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DepartedHistory, DomainQueries, StaffDomainStatus};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{OperationQueries, RequestFacts, StaffActions, StaffReviewHistory};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;
/** What happened to one domain, newest first, for staff and its customer alike. An entry is its kind, how it ended (outcome), the
 * facts saved about it, who asked and when; HistoryWords words it. Who, the registrar name, and the request and invoice
 * depend on the reader. What a row did not store has no words. */
final class DomainHistory
{
    /** The kinds that buy a term. Every other request changes a setting. */
    public const ORDERS = ['register', 'transfer', 'renew'];
    /** Outcomes of a request that ended. */
    private const CLOSED = ['done', 'refused', 'unsent', 'unconfirmed'];
    /** The newest requests one page reads. */
    private const LIMIT = 100;
    /** Codes of a closed request that only the registrar's own answer writes. */
    private const REFUSED = ['management_provider_refused', RegistrationRefusals::CODE, 'transfer_provider_rejected', TransferRejections::CODE, ResultReason::RestorationRefused->value, ...ResultReason::REFUSED_HOLDS];
    private array $entries = [];
    /** @var array<int,RenewalAttempt> */
    private array $renewals = [];
    private ?array $off = null;
    /** @var array<string,true> kinds whose reason was read */
    private array $asked = [];
    private Collection $invoices;
    private readonly array $policy;
    private function __construct(private readonly Domain $d, private readonly DomainStateInputs $in, private readonly Reader $reader, private readonly \DateTimeImmutable $now)
    { $this->policy = rescue(static fn () => $d->renewal_policy, null, false) ?? []; }
    /** @return list<array{kind:string,outcome:string,facts:array,tone:string,title:string,lines:list<string|\Illuminate\Support\HtmlString>,who:?string,at:?\DateTimeInterface,request:?int,reference:?string,owner_id:?int,domain_id:int,invoice:?Invoice}> */
    public static function entries(Domain $d, DomainStateInputs $in, Reader $reader): array
    {
        $history = new self($d, $in, $reader, app(Clock::class)->now());
        $history->requests(); $history->staffChanges(); $history->events(); $history->end();
        return $history->read();
    }
    /** @param string $outcome done; queued or held (never sent); sent or review (at the registrar); refused, unsent or unconfirmed (closed); found at the registrar; cancelled */
    private function add(string $kind, string $outcome, ?\DateTimeInterface $at, array $facts = [], ?array $by = null, ?Operation $op = null, ?Invoice $invoice = null, ?string $reference = null): void
    { $this->entries[] = compact('kind', 'outcome', 'facts', 'at', 'by', 'invoice', 'reference') + ['request' => $op?->id]; }
    /** This holding's newest requests and the steps of their plans, with everything read about them here in batches, once for both readers. @return array{0:Collection,1:Collection,2:array<int,RenewalAttempt>,3:Collection} */
    private static function load(Domain $d, array $policy): array
    {
        $ops = DomainQueries::operations($d)->withAcquisitionStep()->whereNotLike('operation_key', '%:step:%')->whereNotLike('operation_key', '%:prerequisite')->orderByDesc('id')->limit(self::LIMIT)->get();
        $steps = $ops->flatMap(static fn (Operation $op) => array_column(ManagementSequence::plan(rescue(static fn () => $op->policy['management'] ?? null, null, false))['steps'] ?? [], 'key'))->diff($ops->pluck('operation_key'));
        $all = $steps->isEmpty() ? $ops : $ops->concat($d->operations()->whereIn('operation_key', $steps)->get());
        $all->each(fn (Operation $op) => $op->setRelation('domain', $d));
        Operation::loadManagementAttempts($all); Operation::loadAcquisitionAttempts($ops);
        $ids = [...$ops->pluck('invoice_id'), ...array_column($policy['departure']['invoices'] ?? [], 'invoice_id')];
        $invoices = array_filter($ids) === [] ? collect() : Invoice::whereIn('id', array_filter($ids))->where('user_id', $d->user_id)->get()->keyBy('id');
        return [$ops, $all, RenewalAttempt::loaded($ops), $invoices];
    }
    private function requests(): void
    {
        [$ops, $all, $this->renewals, $this->invoices] = AccountPageReads::get(self::class, (int) $this->d->id, fn () => self::load($this->d, $this->policy)); $closed = DepartedHistory::closed($this->d);
        $money = $this->in->money($ops->filter->moneyRecorded()->pluck('invoice_id'));
        foreach ($ops as $op) {
            try {
                if (!in_array((int) $op->id, $closed, true)) { in_array($op->action, self::ORDERS, true) ? $this->order($op, $all) : $this->change($op, $all); }
                if ($op->moneyRecorded()) { $this->refund($op, $money); }
            } catch (DecryptException) { $this->add('unreadable', 'done', $op->created_at, op: $op); }
        }
    }
    /** Null while it waits for the customer, and once it was closed on purpose. */
    private function outcome(Operation $op, Collection $all, string $key): ?string
    {
        if (ManagementEvidence::emailUnproven($op)) { return 'unconfirmed'; }
        $left = StaffReviewHistory::leftAt($op, $this->renewals[$op->id] ?? null) !== null;
        if ($left && (RegistrarCheck::unconfirmedPaidOrder($op) || $op->state === 'uncertain' && $op->funding_basis === 'non_billable_management')) {
            $review = ObligationAlerts::review($op, $all, $this->d, $this->now->getTimestamp(), $this->renewals[$op->id] ?? null);
            return $review === ObligationAlerts::ACTIVE ? 'review' : 'sent';
        }
        if ($op->state === 'rejected' && ($key !== 'under_review' || !$left)) {
            $final = in_array($op->safe_code, WriteHeld::FINAL_REFUSALS, true);
            return match (true) {
                in_array($op->safe_code, self::REFUSED, true) => 'refused', !$final && RequestStatus::closed($op->state, $op->safe_code) => null,
                default => $left && !$final ? 'unconfirmed' : 'unsent',
            };
        }
        return match ($key) {
            'completed' => 'done', 'in_progress' => $left ? 'sent' : 'queued',
            // The page's own notice asks the customer to act at the old registrar, so support isn't checking it.
            'under_review' => !$left ? 'held' : ($op->safe_code === RequestStatus::NEEDS_ACTION || $op->state === 'uncertain' && rescue(fn () => $this->in->scheduled($op, $this->renewals[$op->id] ?? null), false, false) ? 'sent' : 'review'), default => null,
        };
    }
    /** A registration, transfer or renewal. */
    private function order(Operation $op, Collection $all): void
    {
        $waiting = BalanceRetries::waitingForDailyLimit($op);
        $outcome = $waiting ? 'queued' : $this->outcome($op, $all, RequestStatus::key(RequestStatus::readsAs($op->state, $op->safe_code, $this->paused($op))));
        if ($outcome === null) { return; }
        $free = $op->funding_basis === 'complimentary'; $invoice = $this->invoices->get($op->invoice_id);
        // A transfer whose old expiry was never read proves no added year.
        $years = $op->action !== 'transfer' || rescue(static fn () => ($op->acquisitionAttempt()?->reconciliation()['base_expiry'] ?? null) !== null, false, false);
        $this->finish($op, $op->action, $outcome, ['years' => $years ? (int) $op->term : null, 'free' => $free, 'waiting' => $waiting], match (true) {
            isset($op->policy['renewal_auto_pay']), $op->action === 'renew' && isset($op->policy['account_complimentary']) => ['Auto-renew'],
            !$free && $op->action === 'renew' && $op->authorized_by !== null && $invoice => [(int)$op->authorized_by, (int)$op->authorized_by !== (int)$invoice->user_id],
            $free && $op->authorized_by !== null && !isset($op->policy['account_complimentary']) => [(int) $op->authorized_by, true],
            default => $invoice === null ? null : [(int) $invoice->user_id, false],
        }, $outcome === 'done' && !$free ? $invoice : null);
    }
    /** A change to a setting. A plan is told by its request, and stands as the step that decides it. */
    private function change(Operation $request, Collection $all): void
    {
        $management = $request->policy['management'] ?? null; $kind = ManagementProgress::setting($request->action);
        if ($management === null || !HistoryWords::tells($kind)) { return; }
        $op = ManagementSequence::index($management) === null ? $request : ManagementSequence::deciding($request, $all);
        $paused = $this->paused($op); $outcome = $this->outcome($op, $all, ManagementProgress::statusKey($op, $this->d, $paused) ?? RequestStatus::key(RequestStatus::readsAs($op->state, $op->safe_code, $paused)));
        if ($outcome === null) { return; }
        $this->finish($op, $kind, $outcome, $this->what($request, $management, $kind, $outcome, $all), [isset($management['actor_id']) ? (int) $management['actor_id'] : null, ($management['reason'] ?? null) !== 'owner_request']);
    }
    private function finish(Operation $op, string $kind, string $outcome, array $facts, ?array $by, ?Invoice $invoice = null): void
    {
        // The queue's own reason is for staff. It reads the whole release check, so only the newest request of a kind asks.
        if ($this->reader === Reader::Staff && in_array($outcome, ['queued', 'held'], true) && !isset($this->asked[$kind])) {
            $this->asked[$kind] = true; $reason = RequestFacts::reason($op, accounts: $this->off());
            if ($reason !== null) { $facts['reason'] = StaffDomainStatus::sentence($reason); }
        }
        if ($outcome === 'unsent') { $facts['code'] = $op->safe_code; }
        $reference = null;
        if (in_array($op->action, ['dns','nameservers'], true) && ($op->policy['management']['checked_dns']['target'][2] ?? null) === (int)$this->d->user_id) {
            $reference = ChangeReference::fromOperation((int)$this->d->user_id, $op->operation_key);
        } elseif ($op->action === 'renew' && ($op->policy['renewal']['user_id'] ?? null) === (int)$this->d->user_id) {
            $reference = $op->policy['renewal']['reference'] ?? null;
        }
        $this->add($kind, $outcome, in_array($outcome, self::CLOSED, true) ? $op->completed_at ?? $op->created_at : $op->created_at,
            $facts, $by, $op, $invoice, $reference);
    }
    /** Orders are off for this queued request's account. Only staff read that. */
    private function paused(Operation $op): bool
    { return $this->reader === Reader::Staff && $op->state === 'queued' && Operations::unclaimed($op) && OperationQueries::ordersOff($op, $this->off()); }
    private function off(): array { return $this->off ??= OperationQueries::ordersOffAccounts(); }
    private function what(Operation $op, array $management, string $kind, string $outcome, Collection $all): array
    {
        $input = ManagementSequence::replayInput($management) ?? [];
        return match ($kind) {
            'nameservers' => ['from' => $management['from'] ?? null, 'to' => $input['nameservers'] ?? []],
            'contacts' => ['role' => $input['role'] ?? 'all', 'fields' => $management['fields'] ?? []],
            'lock' => ['on' => (bool) ($input['locked'] ?? true)], 'privacy' => ['on' => $op->action === 'privacy_enable'],
            'forwarding' => ['on' => ($input['target'] ?? false) !== false, 'to' => ($input['target'] ?? false) ?: null],
            'ds' => ['change' => $op->action === 'ds_add' ? 'added' : 'deleted', 'key_tag' => $input['ds']['key_tag'] ?? null],
            'glue' => ['change' => ['glue_add' => 'added', 'glue_update' => 'changed', 'glue_delete' => 'deleted'][$op->action], 'host' => $input['host'] ?? '', 'ip' => $input['ip'] ?? ''],
            // Only a registrar that takes one record at a time leaves what each change did, also when a later one failed.
            'dns' => in_array($outcome, self::CLOSED, true) && ManagementSequence::index($management) !== null ? ['records' => OwnerRecords::changes($op, $this->d, $all)] : [],
            default => [],
        };
    }
    /** Money that went back: only what has arrived. */
    private function refund(Operation $op, \Closure $moneyFor): void
    {
        try { $money = $moneyFor((int) $op->invoice_id); $return = ReturnOutcome::of($op, $money); [$card, $credit] = [$return->refunded(), $return->credited()]; }
        catch (\DomainException) { return; }
        if ($card + $credit === 0) { return; }
        $staff = StaffActions::refundedBy($op); $moved = $return->movedAt();
        $this->add('refund', 'done', $moved === null ? $op->completed_at : new \DateTimeImmutable('@'.$moved), ['action' => $op->action, 'card' => $card, 'credit' => $credit], $staff === null ? null : [$staff, true], $op, $this->invoices->get($op->invoice_id));
    }
    private function staffChanges(): void
    {
        foreach ($this->policy['staff_holdings'] ?? [] as $h) {
            if (in_array($h['action'] ?? null, ['stop', 'resume', 'restored'], true)) { $this->add($h['action'], 'done', new \DateTimeImmutable($h['at']), by: [(int) $h['actor_id'], true]); }
        }
    }
    /** The customer's Auto-renew switch, and what a registrar read found changed without a request of ours (RegistrarChanges). */
    private function events(): void
    {
        foreach (Audit::rows('domain', (int) $this->d->id, ['owner_auto_renew', RegistrarChanges::KIND], 100, owner: (int) $this->d->user_id) as $row) {
            $entry = rescue(static fn () => Audit::details($row), [], false);
            $data = $entry['data'] ?? []; $at = \Carbon\CarbonImmutable::parse($row->occurred_at, 'UTC');
            if ($row->kind === 'owner_auto_renew') {
                if (!isset($data['enabled'])) { continue; }
                $this->add('auto_renew', 'done', $at, ['on'=>(bool)$data['enabled']], [(int)$row->actor_id, (int)$row->actor_id !== (int)$row->owner_id],
                    reference: $entry['reference'] ?? null);
            } elseif (isset($data['setting'])) { $this->add($data['setting'], 'found', $at, in_array($data['setting'], ['lock', 'privacy'], true) ? ['on' => (bool) $data['to']] : ['from' => $data['from'], 'to' => $data['to']]); }
        }
    }
    private function end(): void
    {
        $left = $this->d->status === 'departed' ? $this->policy['departure'] ?? null : null;
        if (isset(HoldingDeparture::REASONS[$left['reason'] ?? ''], $left['confirmed_at'])) {
            $at = new \DateTimeImmutable($left['confirmed_at']); $this->add('departed', 'done', $at, ['reason' => $left['reason']]);
            if ($this->reader === Reader::Staff) { return; }
            // Staff have these invoices in Departure. A refund that arrived already names its own.
            $told = array_column(array_filter($this->entries, static fn (array $e) => $e['kind'] === 'refund'), 'invoice');
            foreach ($left['invoices'] ?? [] as $o) {
                $invoice = in_array($o['outcome'] ?? null, ['cancelled_unpaid', 'credited'], true) ? $this->invoices->get($o['invoice_id']) : null;
                if ($invoice !== null && !in_array($invoice, $told, true)) { $this->add('renew', 'cancelled', $at, invoice: $invoice); }
            }
        } elseif ($this->d->status !== 'departed' && $this->d->provider_expires_at !== null && DomainBilling::expired($this->d, $this->now)) { $this->add('expired', 'done', $this->d->provider_expires_at); }
    }
    /** Newest first, in words, with who asked as this reader knows them. */
    private function read(): array
    {
        $staff = $this->reader === Reader::Staff;
        $hideCustomers = $staff && !Staff::canViewCustomers();
        $actors = array_column($this->entries, 'by');
        if ($hideCustomers) { $actors = array_filter($actors, static fn ($by) => $by[1] ?? false); }
        $names = !$staff ? [] : User::whereIn('id', array_filter(array_column($actors, 0), is_int(...)))->get(['id', 'first_name', 'last_name'])->mapWithKeys(static fn (User $u) => [$u->id => trim($u->first_name.' '.$u->last_name)])->all();
        $registrar = $staff ? Accounts::displayName($this->d->registrar_key) : null;
        $words = new HistoryWords($this->d->registrar_key, $registrar ?? 'the registrar');
        $told = []; $time = static fn (array $e) => [$e['at']?->getTimestamp() ?? 0, $e['request'] ?? 0];
        usort($this->entries, static fn (array $a, array $b) => $time($b) <=> $time($a));
        return array_map(function (array $e) use ($staff, $hideCustomers, $words, $names, &$told): array {
            ['kind' => $kind, 'outcome' => $outcome, 'facts' => $facts, 'by' => $by] = $e; [$id, $support] = ($by ?? []) + [null, false];
            $last = !isset($told[$kind]); $told[$kind] = true;
            // Each referenced request is already restricted to this owner above.
            return [...array_diff_key($e, ['by' => 1]), 'domain_id'=>(int)$this->d->id,
                'owner_id'=>$e['reference'] === null ? null : (int)$this->d->user_id, 'request' => $staff ? $e['request'] : null, 'tone' => HistoryWords::tone($kind, $outcome)->value,
                'title' => $words->title($kind, $outcome, $facts), 'lines' => $words->lines($kind, $outcome, $facts, $last),
                'who' => match (true) {
                    !is_int($id) => $id, $hideCustomers && !$support => Staff::customerNumber($id),
                    $staff => $names[$id] ?? null, $id === (int) $this->d->user_id => 'You', default => $support ? 'Support' : null }];
        }, $this->entries);
    }
}
