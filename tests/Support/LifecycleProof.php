<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;

use Illuminate\Support\Facades\{DB, Schema};
use Paymenter\Extensions\Servers\Domains\Installation\Registry;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, OperationEvent, OperationSchema, Operations, StepKey};

/**
 * Whether a site can pause: holdings, requests and producer ledgers of the named Domains servers plus the global
 * ledgers, hashed whole into one digest and never returned. A request counts as possibly sent once its acquisition
 * started, it has any management attempt, or any unreleased sealed renewal attempt exists, current or not.
 * Each table read stops at ROWS and a larger scope refuses instead of reading more; attempt reads return the current
 * or latest attempt of each listed request's step, never its history.
 */
final class LifecycleProof
{
    public const ROWS = 1000;
    private const TERMINAL = ['succeeded', 'rejected'];
    private const LEDGER_COLUMNS = ['turn', 'due_at', 'leases', 'claim', 'offer_claim'];

    /** The digest, whether nothing is running, and each open request with whether it was never sent. */
    public static function snapshot(array $scope, bool $siteWide = false, bool $observe = false): array
    {
        $state = self::state($scope, false, $siteWide);
        $open = array_values(array_filter($state['requests'], static fn ($row) => !in_array($row['state'], self::TERMINAL, true)));
        $requests = array_map(static fn ($row) => [
            'request' => 'request:'.$row['id'], 'state' => $row['state'], 'safe_code' => $row['safe_code'],
            'invoice_id' => $row['invoice_id'] === null ? null : (int) $row['invoice_id'], 'never_sent' => $row['never_sent']], $open);
        $status = 'paused';
        if ($siteWide) {
            $accounts = DB::table('domains_accounts')->useWritePdo()->limit(self::ROWS + 1)->get(['server_id', 'environment', 'account_fingerprint'])->keyBy('server_id');
            if ($accounts->isEmpty() || $accounts->count() > self::ROWS || $accounts->contains(static fn ($account) => $account->environment !== 'test') || Registry::tables() !== Registry::expectedTables()) {
                $status = 'refused';
            }
            foreach ($state['requests'] as $row) {
                $account = $accounts->get($row['server_id']);
                if (!$account || $account->environment !== 'test' || $account->account_fingerprint !== $row['account_fingerprint']) {
                    $status = 'refused';
                }
            }
        }
        foreach ($open as $row) {
            if ($status === 'refused') { break; }
            if ($siteWide && ($row['state'] === 'held' && $row['retry_lane'] !== null
                || !$observe && !self::paymentWait($row) && in_array($row['state'], [...OperationEvent::CLAIMABLE, ...OperationEvent::UNCONFIRMED], true))) {
                $status = 'scheduler_work';
                continue;
            }
            if (!($row['state'] === 'held' || self::paymentWait($row)) || !$row['never_sent'] || $row['retry_lane'] !== null
                || $siteWide && ($row['state'] === 'held'
                    ? !in_array($row['safe_code'], ['staff_review_required', 'usd_balance_required'], true)
                    : DB::table('invoices')->useWritePdo()->where('id', $row['invoice_id'])->value('status') !== 'pending')) {
                $status = 'refused';
            }
        }
        if (self::ledgersBusy($state['ledgers'])) { $status = 'refused'; }
        $paused = $status === 'paused';
        return ['digest' => !$siteWide || $paused ? self::digest($state) : null, 'paused' => $paused, 'requests' => $requests]
            + ($siteWide ? ['status' => $status] : []);
    }

    public static function state(array $scope, bool $lock, bool $siteWide = false): array
    {
        $servers = array_map('intval', $scope['servers'] ?? []);
        if (!$servers) { throw new \DomainException('Lifecycle scope needs the Domains servers.'); }
        $read = static function (string $table, array $columns, string $order = 'id', bool $global = false) use ($servers, $lock, $siteWide): array {
            $query = DB::table($table)->useWritePdo()->select($columns)->orderBy($order)->limit(self::ROWS + 1)
                ->when(!$global && !$siteWide, static fn ($q) => $q->whereIn('server_id', $servers));
            $rows = ($lock ? $query->lockForUpdate() : $query)->get()->all();
            if (count($rows) > self::ROWS) {
                throw new \DomainException($table.' has more than '.self::ROWS.' rows in this scope, so the proof stopped. Name fewer servers.');
            }
            return array_map(static fn ($row) => (array) $row, $rows);
        };
        // Holdings before requests, the Domains lock order.
        $holdings = $read('domains_domains', ['*']);
        $requests = $read('domains_operations', ['*']);
        $requestIds = array_map('intval', array_column($requests, 'id'));
        $starts = OperationAttempts::latestAcquisitions($requestIds, $lock);
        // Management keeps its timestamps on attempt rows, so any management attempt counts as possibly sent.
        $managed = OperationAttempts::latestManagement($requestIds, $lock);
        $renewals = OperationAttempts::sealedMany($requestIds, StepKey::renew());
        // A current unreleased renewal claim is also running work, even before sealing.
        $current = $siteWide ? DB::table(OperationSchema::STEPS.' as s')->useWritePdo()
            ->join(OperationSchema::ATTEMPTS.' as a', 'a.id', '=', 's.current_attempt_id')
            ->whereIn('s.operation_id', $requestIds)->where('s.step_type', 'renew')->where('s.sequence', 1)
            ->whereNull('a.released_at')->pluck('s.operation_id')->all() : [];
        foreach ($requests as &$row) {
            $row['never_sent'] = $row['completed_at'] === null && ($starts[(int) $row['id']]['start'] ?? null) === null
                && !isset($managed[(int) $row['id']]) && !isset($renewals[(int) $row['id']]) && !in_array($row['id'], $current);
        }
        unset($row);
        $ledgers = [];
        foreach (Registry::tables() as $table) {
            $columns = Schema::getColumnListing($table);
            // A ledger without server_id, such as the public read pool, is global and read whole. Holdings and requests
            // are read above, so a request's own due time does not make its table a producer ledger.
            if (in_array($table, ['domains_domains', 'domains_operations'], true) || !array_intersect($columns, self::LEDGER_COLUMNS)) { continue; }
            if ($table === 'domains_accounts') {
                // Account identity secrets are not producer state.
                $columns = array_values(array_filter($columns, static fn ($c) => in_array($c, ['id', 'server_id'], true) || str_starts_with($c, 'offer_')));
            }
            $ledgers[$table] = $read($table, $columns, $columns[0], !in_array('server_id', $columns, true));
        }
        return compact('requests', 'holdings', 'ledgers');
    }

    /** Waiting for payment: a paid transfer still missing its code is not unpaid work and keeps the site from pausing. */
    public static function paymentWait(array $row): bool
    { return $row['state'] === OperationEvent::Wait->target() && $row['safe_code'] !== Operations::CODE_WAIT; }

    public static function digest(array $state): string
    {
        $canonical = static function ($value) use (&$canonical) {
            if (!is_array($value)) { return is_int($value) || is_float($value) ? (string) $value : $value; }
            if (!array_is_list($value)) { ksort($value); }
            return array_map($canonical, $value);
        };
        return hash('sha256', json_encode($canonical($state), JSON_THROW_ON_ERROR));
    }

    private static function ledgersBusy(array $ledgers): bool
    {
        foreach ($ledgers as $rows) {
            foreach ($rows as $row) {
                foreach ($row as $key => $value) {
                    if ((in_array($key, ['claim', 'offer_claim'], true) && $value !== null)
                        || (in_array($key, ['lease_until', 'offer_lease'], true) && $value !== null && (int) $value !== 0)
                        || (in_array($key, ['leases', 'active'], true) && $value !== null && json_decode((string) $value, true) !== [])) {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}
