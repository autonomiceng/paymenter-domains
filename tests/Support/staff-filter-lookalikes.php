<?php
// Simultaneous native filter discriminators; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Carbon\{Carbon, CarbonImmutable};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ListOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus;
/** The fixed domain status group of each real order row in staff-filter-lookalikes-test.php. */
const STAFF_REAL_LOOKALIKE_GROUPS = ['held' => 'under_review', 'pending' => 'pending_registration', 'uncertain' => 'under_review',
    'replied' => 'pending_transfer', 'running' => 'pending_transfer', 'queued' => 'pending_transfer', 'unpaid' => 'awaiting_payment'];

/** Every lookalike has its own current, identity-matching holding and request. */
function staffFilterLookalikes(Domain $seed, bool $expiry = false, array $real = []): array
{
    $cases = [
        'contact_hold' => ['register', 'held', 'paid_invoice', 'contact_details_required'],
        'succeeded' => ['transfer', 'succeeded', 'paid_invoice', null],
        'provider_rejected' => ['transfer', 'rejected', 'paid_invoice', 'transfer_provider_rejected'],
        'timeout' => ['transfer', 'rejected', 'paid_invoice', 'transfer_code_timeout'],
        'registration_rejected' => ['register', 'rejected', 'paid_invoice', 'preflight_failed'],
        'renewal_rejected' => ['renew', 'rejected', 'paid_invoice', 'renewal_cost'],
        'complimentary_timeout' => ['transfer', 'rejected', 'complimentary', 'transfer_code_timeout'],
        'contacts_rejected' => ['contacts', 'rejected', 'paid_invoice', 'transfer_code_timeout'],
        'reasonless' => ['register', 'rejected', 'paid_invoice', null],
        'credited_timeout' => ['transfer', 'rejected', 'paid_invoice', 'transfer_code_timeout'],
    ];
    if ($expiry) {
        foreach (['yesterday', 'today', 'window_end', 'after_window'] as $key) {
            $cases[$key] = ['transfer', 'succeeded', 'paid_invoice', null];
        }
    }
    // Rows whose status comes from money, the worker or the registrar are real orders (staffRealLookalikes).
    $rows = $real;
    foreach ($cases as $key => [$action, $state, $basis, $reason]) {
        $label = 'filter-'.str_replace('_', '-', $key).'-placeholder';
        $days = match ($key) { 'yesterday' => -1, 'today' => 0, 'window_end' => 30, 'after_window' => 31, default => 120 };
        $domain = $seed->replicate()->fill(['domain' => $label.'.'.$seed->tld, 'sld' => $label,
            'service_id' => 1000 + count($rows), 'status' => 'active',
            'provider_expires_at' => CarbonImmutable::today()->addDays($days)->format('Y-m-d')]);
        $domain->save();
        $operation = $seed->operations()->sole()->replicate()->fill(['domain_id' => $domain->id,
            'service_id' => $domain->service_id, 'authority_generation' => $domain->authority_generation,
            'operation_key' => $label, 'action' => $action, 'state' => $state, 'funding_basis' => $basis, 'invoice_id' => null, 'invoice_item_id' => null,
            'safe_code' => $reason, 'policy' => [], 'payload' => [], 'cost' => [], ...MoneyFacts::blank()]);
        $operation->save();
        if ($key === 'credited_timeout') { MoneyFacts::retain($operation, MoneyFacts::credit(null, [])); }
        $rows[$key] = ['domain' => $domain, 'operation' => $operation];
    }
    return $rows;
}

/** Exercise Filament's deferred Apply action and exact membership in the same fixture population. */
function staffAssertLookalikeFilter($viewer, string $page, string $filter, mixed $value, array $rows, string $kind, array $keys): void
{
    $yes = $no = [];
    foreach ($rows as $key => $pair) {
        if (in_array($key, $keys, true)) { $yes[] = $pair[$kind]; } else { $no[] = $pair[$kind]; }
    }
    $component = Livewire::actingAs($viewer)->test($page)->searchTable('filter-')->filterTable($filter, $value);
    $component->set('tableDeferredFilters', $component->get('tableFilters'))->call('applyTableFilters')
        ->assertCanSeeTableRecords($yes)->assertCanNotSeeTableRecords($no)->assertCountTableRecords(count($yes));
}

/** $real: the real orders' rows by lookalike key (staff-filter-lookalikes-test.php); every other row is stored. */
function staffDomainFilterLookalikes($viewer, Domain $seed, array $real): void
{
    $mutableNow = Carbon::getTestNow(); $immutableNow = CarbonImmutable::getTestNow();
    Carbon::setTestNow('2026-10-20 12:00:00'); CarbonImmutable::setTestNow('2026-10-20 12:00:00');
    DB::beginTransaction();
    try {
        $rows = staffFilterLookalikes($seed, true, $real);
        Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable('filter-')
            ->assertCanSeeTableRecords(array_column($rows, 'domain'))->assertCountTableRecords(count($rows));
        staffAssertLookalikeFilter($viewer, ListDomains::class, 'expiring', '30', $rows, 'domain', ['today', 'window_end']);
        // Registrar rejection remains distinct from a final answer.
        $ids = static fn (Builder $q): array => $q->whereIn('id', array_map(fn ($r) => $r['domain']->id, $rows))->orderBy('id')->pluck('id')->all();
        $keys = static fn (array $names): array => collect($names)->map(fn ($k) => $rows[$k]['domain']->id)->sort()->values()->all();
        same($keys(['provider_rejected']), $ids(DomainQueries::registrarRejected(Domain::query())), 'Registrar rejected transfers query');
        // The Status filter selects exactly the rows whose page status is in that group. A real order keeps its own holding and
        // its fixed group; stored rows take each holding status in turn.
        $stored = array_map(fn ($r) => $r['domain']->id, array_diff_key($rows, STAFF_REAL_LOOKALIKE_GROUPS));
        foreach ([null => ['running'], 'active' => ['yesterday', 'today'], 'transfer_pending' => ['provider_rejected'], 'registration_pending' => ['contact_hold'], 'needs_review' => ['succeeded']] as $status => $sample) {
            if ($status) { DB::table('domains_domains')->whereIn('id', $stored)->update(['status' => $status]); }
            $expected = array_fill_keys(array_keys(DomainStatus::SET), []);
            foreach ($rows as $key => $pair) {
                $page = DomainDecisions::status($pair['domain']->fresh())['key'];
                $fixed = STAFF_REAL_LOOKALIKE_GROUPS[$key] ?? null;
                if ($fixed) { same($fixed, $page, 'A real order\'s domain page reads its own status: '.$key); }
                $expected[$fixed ?? $page][] = $key;
            }
            foreach ($expected as $group => $members) {
                same($keys($members), $ids(DomainQueries::status(Domain::query(), [$group])), 'Status filter matches page status: '.($status ?: 'real orders').' as '.$group);
            }
            $group = array_key_first(array_filter($expected, fn ($m) => in_array($sample[0], $m, true)));
            staffAssertLookalikeFilter($viewer, ListDomains::class, 'status', [$group], $rows, 'domain', $expected[$group]);
        }
    } finally {
        DB::rollBack(); Carbon::setTestNow($mutableNow); CarbonImmutable::setTestNow($immutableNow);
    }
    echo "Domain lookalike filters: rejection reason, inclusive expiry window, and status groups passed.\n";
}

function staffOperationFilterLookalikes($viewer, Domain $seed, array $real): void
{
    DB::beginTransaction();
    try {
        $rows = staffFilterLookalikes($seed, false, $real);
        Livewire::actingAs($viewer)->test(ListOperations::class)->searchTable('filter-')
            ->assertCanSeeTableRecords(array_column($rows, 'operation'))->assertCountTableRecords(count($rows));
        // Orders are off on every account here, so the paid order no worker picked up reads Under review, in the word and in the
        // filter; the sealed transfer, the transfer the registrar took as pending and the accepted registration read In progress.
        $failed = ['provider_rejected', 'timeout', 'registration_rejected', 'renewal_rejected', 'complimentary_timeout', 'contacts_rejected', 'reasonless', 'credited_timeout'];
        foreach ([
            [['under_review'], ['held', 'uncertain', 'queued']],
            [['in_progress'], ['pending', 'replied', 'running']],
            [['awaiting_payment'], ['unpaid']],
            [['action_required'], ['contact_hold']],
            [['completed'], ['succeeded']],
            [['failed'], $failed],
            [['cancelled'], []],
            [['under_review', 'completed'], ['held', 'uncertain', 'queued', 'succeeded']],
        ] as [$value, $keys]) {
            staffAssertLookalikeFilter($viewer, ListOperations::class, 'status', $value, $rows, 'operation', $keys);
        }
        staffAssertLookalikeFilter($viewer, ListOperations::class, 'action', ['register'], $rows, 'operation', ['pending', 'contact_hold', 'registration_rejected', 'reasonless']);
        // Failed transfers: Status Failed with Type Transfer.
        $yes = array_map(fn ($key) => $rows[$key]['operation'], ['provider_rejected', 'timeout', 'complimentary_timeout', 'credited_timeout']);
        $component = Livewire::actingAs($viewer)->test(ListOperations::class)->searchTable('filter-')->filterTable('status', ['failed'])->filterTable('action', ['transfer']);
        $component->set('tableDeferredFilters', $component->get('tableFilters'))->call('applyTableFilters')
            ->assertCanSeeTableRecords($yes)->assertCountTableRecords(count($yes));
    } finally { DB::rollBack(); }
    echo "Operation lookalike filters: request statuses, type, failed transfers and multi-status selection passed.\n";
}
