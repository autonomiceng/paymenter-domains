<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\RenewalFunding;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementEvidence};

$management = new DomainManagement($bindings, $clock, new WriteFeatures(management: true), true);
$failures = [];
foreach (['auth_code_email', 'nameservers'] as $action) {
    $peer = null; $driver = null; $calls = [];
    try {
        [$op, $d, $b] = $makeRenewal(placeholderComFixtureName('renew-unknown-'.str_replace('_', '-', $action).'-placeholder.com'), beforeBill:
            static function ($d) use ($action, $management, $user, $clock, &$peer, &$driver, &$calls): void {
                Carbon\Carbon::setTestNow($clock->now()); Carbon\CarbonImmutable::setTestNow($clock->now());
                $binding = AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $d->server_id)->sole());
                $driver = new Management($binding, static function ($origin, $command, $parameters, $timeout) use ($d, &$calls): string {
                    same(0, DB::transactionLevel(), 'Management exchanges stay outside locks');
                    $calls[] = $command;
                    if (in_array($command, ['SynchAuthInfo', 'ModifyNS'], true)) { throw new RuntimeException('Synthetic lost management reply'); }
                    $body = match ($command) {
                        'GetDomainInfo' => '<GetDomainInfo><DomainName DomainNameID="456">'.$d->domain.'</DomainName><Status><Belongs-To>account-enom</Belongs-To></Status></GetDomainInfo>',
                        'GetContacts' => '<GetContacts><Registrant><EmailAddress>finance-owner@example.com</EmailAddress></Registrant></GetContacts>',
                        'GetDNS' => '<dns>ns1.example.com</dns><dns>ns2.example.com</dns>',
                        default => throw new LogicException('Unexpected management exchange'),
                    };
                    return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
                });
                $input = $action === 'nameservers' ? ['nameservers' => ['ns3.example.net', 'ns4.example.net']] : [];
                $peer = $management->request($user, $d->id, $action, $input, hash('sha256', $action), $driver);
                same('uncertain', $management->run($peer->id, $driver)->state, 'Lost management reply remains unknown');
                same('uncertain', $management->reconcile($peer->id, $driver)->state, 'Readback cannot resolve this management request');
                expect(!ManagementEvidence::resolved($peer->fresh(), $d), 'Fixture has an unresolved management peer');
            });
        $before = $peer->fresh()->getRawOriginal(); $managementCalls = $calls;
        DB::transaction(static fn () => RenewalFunding::requireCurrent($op, HoldingLocks::take($d)));
        // The exception is renewal-specific: lock changes and another email still wait for this peer.
        commerceReject(fn () => $management->request($user, $d->id, 'lock', ['locked' => false], hash('sha256', 'lock-'.$action), $driver));
        if ($action === 'auth_code_email') {
            same($peer->id, $management->request($user, $d->id, 'auth_code_email', [], hash('sha256', 'email-'.$action), $driver)->id, 'Repeat email returns the original unresolved request');
        } else {
            commerceReject(fn () => $management->request($user, $d->id, 'auth_code_email', [], hash('sha256', 'email-'.$action), $driver));
        }
        [$engine, $writer, $completion] = $compose($b); $writes = $state->writes;
        same('pending', $engine->run($op->id, $writer)->state, 'Paid renewal dispatches beside unconfirmed '.$action);
        same($writes + 1, $state->writes, 'Renewal sends once');
        $state->expiry = '2028-10-18'; $state->charge = '8.00';
        same('succeeded', $completion->run($op->id)->state, 'Exact renewal charge and expiry complete beside '.$action);
        same('2028-10-18', $d->fresh()->provider_expires_at->format('Y-m-d'), 'Renewal advances confirmed expiry');
        same($before, $peer->fresh()->getRawOriginal(), 'Renewal preserves the unknown management operation byte for byte');
        same($managementCalls, $calls, 'Renewal never resends or acknowledges management');
        expect(($peer->fresh()->managementAttempt()?->ack ?? []) === [], 'No management acknowledgement is invented');
        echo 'PASS renewal beside unconfirmed '.$action."\n";
    } catch (Throwable $error) {
        $failures[] = $action.': '.$error->getMessage();
        echo 'FAIL renewal beside unconfirmed '.$action.': '.$error->getMessage()."\n";
    }
    Cache::flush();
}
// A renewal the registrar took holds no other change, in either order. An unknown send still holds them all.
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
[$op, $d, $b, $invoice] = $makeRenewal(placeholderComFixtureName('renew-waiting-changes-placeholder.com'));
$syncNow = static function () use ($clock): void { Carbon\Carbon::setTestNow($clock->now()); Carbon\CarbonImmutable::setTestNow($clock->now()); };
$syncNow();
$set = (object) ['ns' => ['ns1.example.com', 'ns2.example.com'], 'locked' => true, 'sent' => []];
$driver = new Management($b, static function ($origin, $command, $p, $timeout) use ($d, $set): string {
    if ($command === 'ModifyNS') { $set->sent[] = $command; $set->ns = array_values(array_filter($p, static fn ($k) => preg_match('/^NS[0-9]+$/D', $k) === 1, ARRAY_FILTER_USE_KEY)); }
    if ($command === 'SetRegLock') { $set->sent[] = $command; $set->locked = $p['UnlockRegistrar'] === 0; }
    $body = match ($command) {
        'GetDomainInfo' => '<GetDomainInfo><DomainName DomainNameID="456">'.$d->domain.'</DomainName><Status><Belongs-To>account-enom</Belongs-To></Status></GetDomainInfo>',
        'GetDNS' => implode('', array_map(static fn ($ns) => '<dns>'.$ns.'</dns>', $set->ns)),
        'GetRegLock' => '<Reg-Lock>'.(int) $set->locked.'</Reg-Lock>',
        'ModifyNS', 'SetRegLock' => '<InfoSynched>true</InfoSynched><OrderID>7001</OrderID>',
        default => throw new LogicException('Unexpected management exchange '.$command),
    };
    return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
});
$change = static fn (string $action, array $input, string $nonce) => $management->request($user, $d->id, $action, $input, hash('sha256', $nonce), $driver);
[$engine, $writer, $completion] = $compose($b); $writes = $state->writes; $state->expiry = '10/18/2027 5:00:00 AM';
same('pending', $engine->run($op->id, $writer)->state, 'The registrar took the renewal');
$actions = array_values(array_diff(ManagementProgress::ACTIONS, ['contact_profile'])); $refused = null; $open = $management->available($user, $d, $driver, $actions, $refused);
same([], array_values(array_diff(['nameservers', 'dns', 'srv', 'forwarding', 'ds_add', 'glue_add', 'contacts', 'lock', 'privacy_enable'], $open)), 'Every change stays open while the renewal waits');
$alert = static fn ($op) => ObligationAlerts::review($op->fresh(), $op->domain->operations()->get(), $op->domain->fresh(), $clock->now()->getTimestamp());
same(ObligationAlerts::CLEAR, $alert($op), 'Nobody has a step before the first check');
same(null, $refused, 'No request holds the domain, so no page says one does');
Cache::flush(); // The account's next write waits a minute after the renewal's.
$first = $change('nameservers', ['nameservers' => ['ns3.example.net', 'ns4.example.net']], 'beside-renewal');
same('succeeded', $management->run($first->id, $driver)->state, 'A change finishes while the renewal waits');
// A change saved while the renewal's own check reads the registrar leaves confirmation to the next read.
$state->expiry = '2028-10-18'; $state->charge = '8.00'; $second = null;
$state->duringCommand = null; $state->during = static function () use ($change, &$second): void { $second = $change('lock', ['locked' => false], 'during-renewal-check'); };
same('pending', $completion->run($op->id)->state, 'The check that a change overtook settles nothing');
expect($second !== null, 'The change was saved during the check');
$clock->instant = $clock->now()->setTimestamp($op->fresh()->policy['status_check']['next_at']); $syncNow();
same('succeeded', $completion->run($op->id)->state, 'The renewal is confirmed beside the waiting change');
same(['2028-10-18', $writes + 1, 'paid'], [$d->fresh()->provider_expires_at->format('Y-m-d'), $state->writes, $invoice->fresh()->status], 'One send, one paid invoice, the confirmed expiry');
same(['ns3.example.net', 'ns4.example.net'], \Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::storedNameservers($d->fresh()), 'The renewal keeps the saved change');
Cache::flush();
same('succeeded', $management->run($second->id, $driver)->state, 'The change saved during the check still runs');
same([['ModifyNS', 'SetRegLock'], '2028-10-18'], [$set->sent, $d->fresh()->provider_expires_at->format('Y-m-d')], 'Each change is sent once and leaves the new expiry');
Cache::flush();
[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('renew-charge-wait-placeholder.com')); $syncNow();
[$engine, $writer, $completion] = $compose($b);
same('pending', $engine->run($op->id, $writer)->state, 'The registrar accepted the renewal');
$clock->instant = $clock->now()->modify('+119 minutes'); $syncNow();
$state->charge = '9.00'; $state->orderExpiry = $state->after; $state->after = ''; $state->calls = [];
$checked = $completion->run($op->id);
expect(in_array(ReadCommand::Order, $state->calls, true), 'The check reads the order with the higher charge');
same(ObligationAlerts::CLEAR, $alert($op), 'An accepted renewal stays quiet at 1:59 even with a different charge');
$clock->instant = $clock->now()->modify('+1 minute'); $syncNow();
expect($checked->policy['status_check']['next_at'] > $clock->now()->getTimestamp(), 'Another renewal check is still planned');
same(ObligationAlerts::ACTIVE, $alert($op), 'At two hours staff must check the renewal');
Cache::flush();
[$op, $d, $b] = $makeRenewal(placeholderComFixtureName('renew-lost-changes-placeholder.com')); $syncNow();
[$engine, $writer] = $compose($b); $state->lost = true;
same('uncertain', $engine->run($op->id, $writer)->state, 'The renewal reply was lost'); $state->lost = false;
$driver = new Management($b, static fn () => throw new LogicException('A held change reads nothing')); $refused = null;
same([[], (int) $op->id], [$management->available($user, $d, $driver, $actions, $refused), $refused], 'An unknown renewal send holds every change');
same(ObligationAlerts::ACTIVE, $alert($op), 'And needs staff at once');
$op->update(['policy' => [...$op->fresh()->policy, 'status_check' => ['outcome' => 'deferred', 'reason' => 'scheduled', 'at' => $clock->now()->getTimestamp(), 'next_at' => $clock->now()->getTimestamp() + 3600]]]);
same(ObligationAlerts::ACTIVE, $alert($op), 'Also while its next check is planned');
// A payment review beside a scheduled check keeps its invoice link and the time of the check.
require_once __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/owner-pages.php';
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
staffPanel();auth()->setUser(staffUser(['admin.domains.view','admin.domains.manage','admin.invoices.update']));
app()->instance(\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::class,$owners);
// The late acknowledgement names the order, but the renewal is still uncertain.
$acceptance=['query'=>['name'=>$d->domain,'years'=>1],'order_reference'=>'9002'];
sealRenewal($op->fresh(),reply:RenewalReply::reply(\Paymenter\Extensions\Servers\Domains\Data\SendState::Sent,'accepted',['acceptance'=>$acceptance]),at:$clock->now());
DB::table('domains_observation_work')->where('domain_id',$d->id)->update(['due_at'=>$clock->now()->getTimestamp()+7200]);
$original=$d->fresh()->latestAcquisition;
ObligationAlerts::record($d,'acquisition_late_money',$clock->now()->getTimestamp(),(int)$original->id,'late');
$service=\Paymenter\Extensions\Servers\Domains\Contracts\Reads::staffServiceNotice((int)$d->service_id);
$page=\Livewire\Livewire::test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id])->assertSuccessful()->html();
$dom=new DOMDocument();@$dom->loadHTML('<?xml encoding="utf-8" ?>'.$page);
$xpath=new DOMXPath($dom);$notice=$xpath->query('//*[@data-piece="page-notice"]')->item(0);
expect($notice!==null,'The combined notice appears on the domain');
$next=$op->fresh()->policy['status_check']['next_at'];
$links=$xpath->query('.//a|.//button',$notice);
same([1,$service['link']['url'],true,true],
    [$links->length,$links->item(0)?->getAttribute('href'),
        str_contains($service['text'],\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($next)),
        strtotime($xpath->evaluate('string(.//time/@datetime)',$notice))===$next],
    'Both pages keep one invoice action and the scheduled renewal check');
expect(str_contains($service['link']['url'],'invoices/'.$original->invoice_id.'/'),'Staff open the invoice that needs review');
DB::table('domains_observation_work')->where('domain_id',$d->id)->update(['due_at'=>0,'safe_code'=>'records_incomplete','tries'=>5]);
$stopped=\Paymenter\Extensions\Servers\Domains\Contracts\Reads::staffServiceNotice((int)$d->service_id);
expect(str_contains($stopped['text'],\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::cause('records_incomplete')),'Staff see the stopped sync on the service');
same([$service['link'],true],[$stopped['link'],str_contains($stopped['text'],\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($next))],
    'A stopped sync keeps the invoice link and the scheduled renewal check');
echo "PASS changes beside a waiting renewal\n";
if ($failures) { throw new RuntimeException(implode("\n", $failures)); }
$nativeSuccessful = true;
