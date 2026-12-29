<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-records.php';

use App\Helpers\ExtensionHelper;
use Illuminate\Support\Facades\{Cache, Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Contracts\{DnsChanges, DomainChanges};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Models\Domain;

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
$approved = $preview($after);
$change = $approved['token'];
$delete = $preview(null)['token'];
same([$d->domain, true, $after['value']], [$approved['change']['domain'], $approved['change']['in_use'], $approved['change']['after']['value']], 'The owner sees the normalized change and whether the list answers');
$text = DnsChanges::preview($user, $d->id, null, ['type'=>'TXT','name'=>'extra','value'=>'"  keep  "']);
same('  keep  ', $text['change']['after']['value'], 'The preview preserves the spaces the page would send');
$reference = $key();
$send = static fn(string $approved) => DnsChanges::submit($user, $d->id, $reference, $approved);
$status = static fn() => DnsChanges::status($user, $d->id, $reference);
same('no_request', $status()['reason'], 'No operation has committed');
same('invalid_preview', $send(substr($change, 10))['reason'], 'An unreadable token is refused');
$wrongVersion = json_decode(Crypt::decryptString($change), true);
$wrongVersion['checked_dns_version']++;
same('invalid_preview', $send(Crypt::encryptString(json_encode($wrongVersion)))['reason'], 'A different preview format needs fresh approval');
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

// A saved list must not go live between approval and dispatch. Either source can change first.
$outside = ['ns1.example.net','ns2.example.net'];
foreach (['local','registrar','during'] as $source) {
    $answers($outside);
    $state->ns = $outside;
    $inactive = $preview($after)['token'];
    $ref = $key();
    $queued = DnsChanges::submit($user, $d->id, $ref, $inactive);
    same('waiting', $queued['state'], 'The saved list edit was admitted');
    if ($source === 'registrar') { $state->ns = $nameservers; }
    elseif ($source === 'during') { $state->during = static fn() => $answers($nameservers); }
    else { $answers($nameservers); }
    $management->run($queued['operation_id'], $driver);
    $stopped = DnsChanges::status($user, $d->id, $ref);
    same(['refused','delegation_changed'], [$stopped['state'],$stopped['reason']], 'A changed delegation closes the request before sending');
    same(0, count(array_filter($state->calls, fn($call)=>$call[0]==='SetHosts')), 'No write on delegation change');
    same($stopped, DnsChanges::submit($user, $d->id, $ref, $inactive), 'Recover the original refusal');
    same('reference_conflict', DnsChanges::submit($user, $d->id, $ref, $change)['reason'], 'A different approved delegation cannot reuse the reference');
}
$answers($nameservers);
$state->ns = $nameservers;

// Only the shop's saved sibling changed. The registrar would still accept the old list.
$ref = $key();
$queued = DnsChanges::submit($user, $d->id, $ref, $change);
$save([$a, array_replace($txt, ['address'=>'newer'])]);
$state->dns = [$a,$txt];
$management->run($queued['operation_id'], $driver);
same('records_changed', DnsChanges::status($user, $d->id, $ref)['reason'], 'A changed local list after admission stops dispatch');
expect(!in_array('SetHosts', array_column($state->calls, 0), true), 'The stale list was never sent');
$save([$a,$txt]);

// Lose the first response. Use the caller's reference alone, including after the list changed through this request.
$stored = json_decode(json_encode($approved), true);
ksort($stored['change']);
krsort($stored['change']['after']);
$send($stored['token']);
$waiting = $status();
same('waiting', $waiting['state'], 'The committed operation is recoverable before dispatch');
same($waiting, $send($change), 'A repeat returns the same request');
same('reference_conflict', $send($delete)['reason'], 'A different approved change cannot reuse this reference');
same('earlier_request', DnsChanges::submit($user, $d->id, $key(), $change)['reason'], 'A second reference cannot adopt the earlier operation');
same('queued', $d->operations()->where('action','dns')->where('state','queued')->sole()->state, 'Earlier unsent work stays queued');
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
$another = DnsChanges::preview($user, $elsewhere->id, null, $after)['token'];
same('reference_conflict', DnsChanges::submit($user, $elsewhere->id, $reference, $another)['reason'], 'One reference is bound to one domain');
same(0, $elsewhere->operations()->where('action','dns')->count(), 'No second operation');
$state->name = $d->domain;
$save([$txt, array_replace($a, ['address'=>'192.0.2.2'])]);

// The ordinary owner page continues to save through the same engine, independently of checked references.
storefrontViews();
$dnsSend(['key'=>$dnsKey('A','192.0.2.2'), 'record'=>$before]);
$page = $d->operations()->where('action','dns')->latest('id')->firstOrFail();
expect($page->id !== $waiting['operation_id'], 'The page saved a new request');
same('queued', $page->state, 'The ordinary edit is waiting when the nameservers change');
$answers($outside);
$state->ns = $outside;
Cache::flush();
$state->calls = [];
same('succeeded', $management->run($page->id, $driver)->state, 'The queued page edit still updates the saved list after a nameserver switch');
same($before['value'], array_column($state->dns, 'address', 'name')['www'], 'The ordinary edit reached the registrar');
expect(!in_array('GetDNS', array_column($state->calls, 0), true), 'An ordinary save needs no additional delegation read');
same($confirmed, $status(), 'The first reference still describes its own request');
$answers($nameservers);
$state->ns = $nameservers;
foreach (['refused'=>'refused', 'SetHosts'=>'unknown'] as $fault=>$expected) {
    Cache::flush();
    $ref = $key();
    $submitted = DnsChanges::submit($user, $d->id, $ref, $preview(null)['token']);
    $state->fault = $fault;
    $management->run($submitted['operation_id'], $driver);
    $calls = $state->calls;
    $result = DnsChanges::status($user, $d->id, $ref);
    same($expected, $result['state'], 'Distinguish registrar refusal from an unanswered write');
    if ($expected === 'refused') { same('management_provider_refused', $result['reason'], 'The refusal has a reason'); }
    same($calls, $state->calls, 'Reading an outcome sends nothing');
}

// A second customer can use the same reference for a separate purchase and recover only their own edit.
$name = placeholderComFixtureName('checked-dns-peer-placeholder.com');
$cart = commerceCart($other);
commerceAdd($cart, $product, $name);
commerceCheckout($other, $cart)->assertHasNoErrors();
$fundedRegistration = Domain::where('domain', $name)->sole()->operations()->sole();
ExtensionHelper::addPayment((int)$fundedRegistration->invoice_id, null, $fundedRegistration->amount);
[$peer, $peerDriver] = $holding($name);
ObservationRecords::save($peer, ['dns'=>['state'=>'complete','records'=>[]]], $clock->now(), $peerDriver->observationCapabilities());
$token = DnsChanges::preview($other, $peer->id, null, $after)['token'];
$independent = DnsChanges::submit($other, $peer->id, $reference, $token);
same('waiting', $independent['state'], 'The same reference is available to a different owner');
expect(is_int($independent['operation_id']) && $independent['operation_id'] !== $confirmed['operation_id'], 'The owners have distinct operations');
same($independent, DnsChanges::status($other, $peer->id, $reference), 'The second owner recovers the queued edit');
same($confirmed, $status(), 'The first owner still recovers the confirmed edit');
same('not_owner', DnsChanges::status($other, $d->id, $reference)['reason'], 'Knowing a reference gives no access to another domain');

// An accepted staff change loses its authority before a worker starts.
require_once __DIR__.'/Support/staff-panel.php';
$editor = staffUser(['admin.domains.view','admin.domains.manage']);
$dns = DomainChanges::Dns;
$driver = $secondDriver;
$state->name = $elsewhere->domain;
$state->dns = $state->calls = [];
$token = $dns->preview($editor, $user->id, $elsewhere->id, ['after'=>$after])['token'];
$queue = static fn($ref) => $dns->submit($editor, $user->id, $elsewhere->id, $ref, $token);
$queued = $queue($ref = $key());
$editor->role->update(['permissions'=>['admin.domains.view']]);
Cache::flush();
$management->run($queued['operation_id'], $driver);
same('permission_required', $dns->status($user, $user->id, $elsewhere->id, $ref)['reason'], 'A revoked staff edit ends before any preparation');
$editor->role->update(['permissions'=>['admin.domains.view','admin.domains.manage']]);
$management->run($queued['operation_id'], $driver);
same([], $state->calls, 'Restoring a role cannot revive a stopped edit');
$queued = $queue($ref = $key());
$management->run($queued['operation_id'], $driver);
same('confirmed', $dns->status($user, $user->id, $elsewhere->id, $ref)['state'], 'An authorized staff edit is confirmed for the customer');
same(1, count(array_filter($state->calls, fn($call)=>$call[0]==='SetHosts')), 'Only one of the staff edits reached the registrar');
$auto = DomainChanges::AutoRenew;
$off = $auto->preview($user, $user->id, $elsewhere->id, ['enabled'=>false]);
same('reference_conflict', $auto->submit($user, $user->id, $elsewhere->id, $ref, $off['token'])['reason'], 'The staff DNS reference cannot switch billing');
$autoRef = $key();
same('confirmed', $auto->submit($user, $user->id, $elsewhere->id, $autoRef, $off['token'])['state'], 'The same domain can have its own billing change');
same('reference_conflict', $queue($autoRef)['reason'], 'A billing reference cannot queue a staff DNS change');
same('invalid_preview', $auto->submit($user, $user->id, $elsewhere->id, $key(), $token)['reason'], 'A DNS token cannot approve billing');
$nativeSuccessful=true;
echo "checked-dns-change-test.php passed\n";
