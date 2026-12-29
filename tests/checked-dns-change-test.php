<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-records.php';

use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Contracts\DnsChanges;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};

app()->instance(OwnedDomains::class, $owners);
app()->instance(OwnerPorts::class, $ports);
app()->instance(DomainManagement::class, $management);
[$d,$driver] = $holding(placeholderComFixtureName('checked-dns-placeholder.com'));
$save = static function (array $rows) use ($state, $d, $driver, $clock): void {
    $state->dns = $rows;
    ObservationRecords::save($d->fresh(), ['dns'=>['state'=>'complete','records'=>$rows], 'srv'=>['state'=>'complete','records'=>[]]],
        $clock->now(), $driver->observationCapabilities());
};
$a = ['type'=>'A','name'=>'www','address'=>'192.0.2.1','mx_pref'=>10];
$txt = ['type'=>'TXT','name'=>'mail','address'=>'  preserve me  ','mx_pref'=>10];
$save([$a,$txt]);
$before = ['type'=>'A','name'=>'www','value'=>'192.0.2.1'];
$after = ['type'=>'A','name'=>'www','value'=>'192.0.2.2'];
$preview = static fn(?array $next) => DnsChanges::preview($user, $d->id, $before, $next);
$change = $preview($after)['change'];
$delete = $preview(null)['change'];
same([$d->domain, true, $after['value']], [$change['domain'], $change['in_use'], $change['after']['value']], 'The owner sees the normalized change and whether the list answers');
$text = DnsChanges::preview($user, $d->id, null, ['type'=>'TXT','name'=>'extra','value'=>'"  keep  "']);
same('  keep  ', $text['change']['after']['value'], 'The preview preserves the spaces the page would send');
$reference = $key();
$send = static fn(array $approved) => DnsChanges::submit($user, $d->id, $reference, $approved);
$status = static fn() => DnsChanges::status($user, $d->id, $reference);
same('no_request', $status()['reason'], 'No operation has committed');
same('invalid_preview', $send(array_replace($change, ['after'=>null]))['reason'], 'The displayed edit cannot be swapped for a deletion');
$save([array_replace($a, ['address'=>'192.0.2.3']), $txt]);
same('records_changed', $send($change)['reason'], 'A newer record cannot be overwritten');
$save([$a, array_replace($txt, ['address'=>'changed'])]);
same('records_changed', $send($change)['reason'], 'The untouched sibling belongs to the approval too');
same(0, $d->operations()->where('action','dns')->count(), 'A refusal created nothing');
$save([$a,$txt]);
$nameservers = $state->ns;
$answers(['ns1.example.net','ns2.example.net']);
same('records_changed', $send($change)['reason'], 'Preparing a list for later is different from changing a live list');
$answers($nameservers);
$other = commerceUser();
same('not_owner', DnsChanges::submit($other, $d->id, $reference, $change)['reason'], 'Only the owner can submit');
same([], $state->calls, 'Reading, preview and admission made no registrar calls');

// Lose the first response. Use the caller's reference alone, including after the list changed through this request.
$send(json_decode(json_encode($change), true));
$waiting = $status();
same('waiting', $waiting['state'], 'The committed operation is recoverable before dispatch');
same($waiting, $send($change), 'A repeat returns the same request');
same('reference_conflict', $send($delete)['reason'], 'A different approved change cannot reuse this reference');
same('earlier_request', DnsChanges::submit($user, $d->id, $key(), $change)['reason'], 'A second reference cannot adopt the earlier operation');
same('queued', $d->operations()->where('action','dns')->sole()->state, 'Earlier unsent work stays queued');
$management->run($waiting['operation_id'], $driver);
$confirmed = $status();
same(['state'=>'confirmed','reason'=>null,'operation_id'=>$waiting['operation_id']], $confirmed, 'Registrar readback confirmed the operation');
same($confirmed, $send($change), 'An exact replay survives its own changed list');
same(['mail'=>'  preserve me  ','www'=>'192.0.2.2'], array_column($state->dns, 'address', 'name'), 'Only the approved record changed on the wire');
$management->run($waiting['operation_id'], $driver);
same(1, count(array_filter($state->calls, fn($call)=>$call[0]==='SetHosts')), 'The write happened once');
$service = $d->service_id;
DB::table('services')->where('id', $service)->update(['user_id'=>$other->id]);
same(['not_owner','not_owner'], [$status()['reason'], $send($change)['reason']], 'Losing native ownership closes both paths');
DB::table('services')->where('id', $service)->update(['user_id'=>$user->id]);

// A valid approval on a second holding cannot spend the same reference.
[$elsewhere, $secondDriver] = $holding(placeholderComFixtureName('checked-dns-other-placeholder.com'));
ObservationRecords::save($elsewhere, ['dns'=>['state'=>'complete','records'=>[]]], $clock->now(), $secondDriver->observationCapabilities());
$another = DnsChanges::preview($user, $elsewhere->id, null, $after)['change'];
same('reference_conflict', DnsChanges::submit($user, $elsewhere->id, $reference, $another)['reason'], 'One reference is bound to one domain');
same(0, $elsewhere->operations()->where('action','dns')->count(), 'No second operation');
$state->name = $d->domain;
$save([$txt, array_replace($a, ['address'=>'192.0.2.2'])]);

// The ordinary owner page continues to save through the same engine, independently of checked references.
storefrontViews();
$dnsSend(['key'=>$dnsKey('A','192.0.2.2'), 'record'=>$before]);
$page = $d->operations()->where('action','dns')->latest('id')->firstOrFail();
expect($page->id !== $waiting['operation_id'], 'The page saved a new request');
Cache::flush();
same('succeeded', $management->run($page->id, $driver)->state, 'The normal page edit is confirmed');
same($confirmed, $status(), 'The first reference still describes its own request');
foreach (['refused'=>'refused', 'SetHosts'=>'unknown'] as $fault=>$expected) {
    Cache::flush();
    $ref = $key();
    $submitted = DnsChanges::submit($user, $d->id, $ref, $preview(null)['change']);
    $state->fault = $fault;
    $management->run($submitted['operation_id'], $driver);
    $calls = $state->calls;
    $result = DnsChanges::status($user, $d->id, $ref);
    same($expected, $result['state'], 'Distinguish registrar refusal from an unanswered write');
    if ($expected === 'refused') { same('management_provider_refused', $result['reason'], 'The refusal has a reason'); }
    same($calls, $state->calls, 'Reading an outcome sends nothing');
}
$nativeSuccessful=true;
echo "checked-dns-change-test.php passed\n";
