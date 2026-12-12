<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Services\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;

/** A native purchase candidate and retained provider proof, not proof of payment settlement. */
final class TestPurchase extends TestConsole
{
    protected $signature = 'domains:test-purchase {name : Domain name} {user : Native user id}';
    protected $description = 'Read saved TEST purchase outcomes and receipt references as JSON';

    protected function runTest(): int
    {
        $this->step = 'reading the saved purchase';
        $domains = Domain::where('domain', (string) $this->argument('name'))->where('user_id', (int) $this->argument('user'))->nativeOwner((int) $this->argument('user'))->limit(2)->get();
        $out = ['outcome' => $domains->isEmpty() ? 'absent' : 'ambiguous', 'candidate' => null, 'proof' => null, 'renewal_invoice_ids' => []];
        if ($domains->count() === 1) {
            $domain = $domains->sole();
            $account = Account::where('server_id', $domain->server_id)->first();
            if (!$account || $account->environment !== 'test' || DemoData::is($account) || DemoData::is($domain)
                || $account->registrar_key !== $domain->registrar_key || $account->account_fingerprint !== $domain->account_fingerprint
                || !$domain->server?->enabled || $domain->server->extension !== 'Domains') {
                throw new TestRefused('the holding is not on a non-demo TEST account', 'choose a holding on a matching TEST account');
            }
            $register = $domain->operations()->where('action', 'register')->limit(2)->get();
            if ($register->count() === 1) {
                $op = $register->sole();
                $out['outcome'] = match (true) {
                    RequestStatus::key($op->state) === 'completed' => 'completed',
                    in_array($op->state, RequestStatus::FINISHED, true) => 'closed',
                    RequestStatus::needsStaff($op->state, $op->safe_code) => 'stopped',
                    default => 'waiting',
                };
                $out['candidate'] = ['holding_id' => (int) $domain->id, 'request' => 'request:'.$op->id,
                    'service_id' => (int) $domain->service_id, 'order_id' => (int) $domain->service->order_id,
                    'invoice_id' => $op->invoice_id === null ? null : (int) $op->invoice_id, 'registrar' => $domain->registrar_key];
                $out['proof'] = self::receipt($domain, $op, $account);
                $out['renewal_invoice_ids'] = $domain->operations()->where('action', 'renew')->orderBy('id')->limit(3)
                    ->pluck('invoice_id')->filter()->map(static fn ($id) => (int) $id)->values()->all();
            }
        }
        $this->line(json_encode($out, JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }

    private static function receipt(Domain $domain, Operation $op, Account $account): ?array
    {
        if ($domain->status !== 'active' || !$domain->provider_expires_at || $domain->service?->status !== 'active'
            || !in_array($domain->provenance, [null, 'purchased'], true) || $op->funding_basis !== 'paid_invoice'
            || !$op->invoice_id || !$op->invoice_item_id || !$op->completed_at || !$op->confirmed_expires_at
            || $op->confirmed_expires_at > $domain->provider_expires_at) { return null; }
        $binding = AccountBindings::binding($account);
        $historical = clone $domain;
        $historical->provider_expires_at = $op->confirmed_expires_at;
        if (!RenewalAuthority::completed($op, $historical, $binding)
            || !$domain->operations()->whereIn('action', ['register', 'renew'])->where('state', 'succeeded')->get()
                ->contains(static fn (Operation $candidate) => $candidate->completed_at !== null && $candidate->confirmed_expires_at !== null
                    && RenewalAuthority::completed($candidate, $domain, $binding))) { return null; }
        return ['holding_id' => (int) $domain->id, 'service_id' => (int) $domain->service_id,
            'order_id' => (int) $domain->service->order_id, 'invoice_id' => (int) $op->invoice_id,
            'invoice_item_id' => (int) $op->invoice_item_id, 'server_id' => (int) $domain->server_id,
            'registrar' => $domain->registrar_key, 'name' => $domain->domain, 'expires' => $domain->provider_expires_at->format('Y-m-d')];
    }
}
