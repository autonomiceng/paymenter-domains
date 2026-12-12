<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;

use App\Models\{InvoiceItem, Service, User};
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;

trait ConsumerService
{
    /** A retained service, independent of today's product mapping. The consumer owns the service and invoice. */
    public static function serviceRenewalScenario(int $serviceId, string $scenario, ?int $nativeId = null): void
    {
        self::requireSyntheticRun();
        $service = Service::findOrFail($serviceId);
        if ($scenario === 'dated') {
            Domain::withoutEvents(fn()=>Domain::create(['user_id'=>$service->user_id, 'service_id'=>$serviceId,
                'server_id'=>$service->product->server_id, 'registrar_key'=>'enom', 'account_fingerprint'=>str_repeat('a', 64),
                'authority_generation'=>1, 'domain'=>'example.com', 'sld'=>'example', 'tld'=>'com', 'status'=>'active',
                'provider_expires_at'=>'2027-02-01', 'renewal_policy'=>['owner_auto_renew'=>false]]));
            return;
        }
        $domain = Domain::where('service_id', $serviceId)->where('domain', 'example.com')->sole();
        switch ($scenario) {
            case 'owner_on':
            case 'owner_off':
                $domain->updateQuietly(['status'=>'active', 'renewal_policy'=>['owner_auto_renew'=>$scenario === 'owner_on']]);
                return;
            case 'registration_pending':
            case 'transfer_pending':
            case 'needs_review':
            case 'expired':
            case 'cancelled':
                $domain->updateQuietly(['status'=>$scenario]);
                return;
            case 'split':
            case 'restore':
                $owner = $scenario === 'split' ? User::findOrFail($nativeId)->id : $service->user_id;
                Domain::whereKey($domain->id)->update(['user_id'=>$owner]);
                return;
            case 'issued':
                $line = InvoiceItem::findOrFail($nativeId);
                $expiry = $domain->provider_expires_at;
                $op = Operation::withoutEvents(fn()=>Operation::create(\operationRow([
                    ...$domain->only('service_id','server_id','registrar_key','account_fingerprint','authority_generation'),
                    'domain_id'=>$domain->id, 'operation_key'=>RenewalCycles::key($domain), 'action'=>'renew',
                    'term'=>1, 'funding_basis'=>'paid_invoice', 'state'=>'queued',
                    'base_expires_at'=>$expiry, 'expected_expires_at'=>$expiry->addYear(),
                    'policy'=>['price'=>['annual_gross'=>(string)$line->price],
                        'calendar'=>['expiry'=>$expiry->format('Y-m-d'), 'due'=>$line->invoice->due_at->format('Y-m-d')]],
                ], $line)));
                Operations::apply($op, OperationEvent::Wait);
                return;
            case 'test':
                $binding = self::binding($nativeId);
                if ($binding->environment !== Environment::Test || $binding->registrarKey !== 'enom') {
                    throw new \DomainException('Expected an Enom TEST account.');
                }
                $op = $domain->operations()->where('operation_key', RenewalCycles::key($domain))->sole();
                $change = ['server_id'=>$binding->serverId, 'account_fingerprint'=>$binding->fingerprint];
                Domain::whereKey($domain->id)->update($change);
                Operation::whereKey($op->id)->update($change);
                return;
            default:
                throw new \DomainException('Unknown renewal scenario.');
        }
    }
}
