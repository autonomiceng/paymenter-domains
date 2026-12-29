<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';

use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\{ChangeReason, DnsChanges, DomainChanges};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;

$setup('checked-dns', [$a, $txt]);
storefrontViews();
ObservationRecords::save($d, ['dns'=>['state'=>'complete','records'=>$wire->records]], $clock->now(), $driver->observationCapabilities());
$old = ['type'=>'A','name'=>'','value'=>'192.0.2.1'];
$next = ['type'=>'A','name'=>'','value'=>'192.0.2.2'];
$preview = static fn(?array $after) => DnsChanges::preview($user, $d->id, $old, $after);
$ref = $key();
$send = static fn(string $change) => DnsChanges::submit($user, $d->id, $ref, $change);
$status = static fn() => DnsChanges::status($user, $d->id, $ref);
same('other_steps_required', $preview(['type'=>'TXT','name'=>'','value'=>'new'])['reason'], 'Changing type here needs a delete and an add');
$change = $preview($next)['token'];
$delete = $preview(null)['token'];
same(300, $preview(null)['change']['ttl_seconds'], 'A deletion shows the old TTL');
same(300, $preview($next)['change']['ttl_seconds'], 'An update keeps the existing TTL');
same('not_owner', DnsChanges::submit($staff, $d->id, $ref, $change)['reason'], 'Management permission cannot stand in for ownership');
$wire->records[1]['ttl']++;
same('records_changed', $send($change)['reason'], 'A different sibling TTL in the fresh inventory stops the change');
same(0, $d->operations()->where('action','dns')->count(), 'No step was saved');
$wire->records[1]['ttl']--;

// Another submit commits while this one is outside the lock reading the registrar's inventory.
$ms->during = static function () use (&$first, $send, $change): void { $first = $send($change); };
$waiting = $send($change);
same('waiting', $waiting['state'], 'The competing request was accepted');
same($first, $waiting, 'The final lock finds the concurrent operation before checking the now older inventory stamp');
same($waiting['operation_id'], $d->operations()->where('action','dns')->sole()->id, 'One request, one step');
$calls = $ms->calls;
same($waiting, $send($change), 'The planning lock returns the exact request');
same('reference_conflict', $send($delete)['reason'], 'It refuses a different frozen input');
same($calls, $ms->calls, 'A replay needs no fresh registrar reads');
same([], $wire->writes, 'Submission only queued the change');

// During the independent readback the acknowledgement proves the send alone.
$wire->answer = static function () use ($ms, $status, &$during): void {
    $ms->during = static function () use ($status, &$during): void { $during = $status(); };
};
Cache::flush();
$management->run($waiting['operation_id'], $driver);
same('sent', $during['state'], 'A recorded acknowledgement alone is not confirmation');
same('confirmed', $status()['state'], 'The registrar confirmed the exact delta');
same($status(), $send($change), 'A confirmed sequence is still its own receipt');
same(['dnsUpdateRecord'], $wire->writes, 'One record write');
same('not_owner', DnsChanges::status($staff, $d->id, $ref)['reason'], 'Staff cannot look up a customer reference');
// The other writer may even finish before the first inventory read returns. Its own write makes that read stale.
$wire->answer = null;
$again = $key();
$back = DnsChanges::preview($user, $d->id, $next, $old)['token'];
$restore = static fn()=>DnsChanges::submit($user, $d->id, $again, $back);
$ms->during = static function () use ($restore, $management, $driver): void {
    $other = $restore();
    Cache::flush();
    $management->run($other['operation_id'], $driver);
};
$done = $restore();
same('confirmed', $done['state'], 'A stale planning read after a concurrent commit returns the original operation');
same($done, DnsChanges::status($user, $d->id, $again), 'The two submissions agree after readback');
same(['dnsUpdateRecord','dnsUpdateRecord'], $wire->writes, 'One send for each of the two distinct approvals');

// The regular page may replace a queued sequence whose configuration no longer matches. A checked edit never does.
$add = ['type'=>'A','name'=>'extra','value'=>'192.0.2.5'];
$approved = DnsChanges::preview($user, $d->id, null, $add)['token'];
$dnsSend(['record'=>['type'=>'TXT','name'=>'new','value'=>'earlier']]);
$earlier = $latest();
same('queued', $earlier->state, 'The earlier page request is still unsent');
Server::whereKey($d->server_id)->update(['name'=>'Updated configuration']);
same('earlier_request', DnsChanges::submit($user, $d->id, $key(), $approved)['reason'], 'An approval cannot replace stale work');
same(['queued',$earlier->id], [$earlier->fresh()->state, $latest()->id], 'No retirement or new operation');
$dnsSend(['record'=>$add]);
same('management_retired', $earlier->fresh()->safe_code, 'The ordinary page still replaces that same request');
// The registrar's current delegation is checked during planning and again before the write.
$setup('checked-delegation', [$a,$txt]);
ObservationRecords::save($d, ['dns'=>['state'=>'complete','records'=>$wire->records]], $clock->now(), $driver->observationCapabilities());
$token = DnsChanges::preview($user, $d->id, $old, $next)['token'];
$nameservers = $ms->ns;
$ms->ns = ['ns1.example.net','ns2.example.net'];
same('delegation_changed', DnsChanges::submit($user, $d->id, $key(), $token)['reason'], 'A stale local delegation cannot pass planning');
$ms->ns = array_reverse($nameservers);
$ref = $key();
$queued = DnsChanges::submit($user, $d->id, $ref, $token);
same('waiting', $queued['state'], 'Delegation order is immaterial');
$ms->ns = ['ns1.example.net','ns2.example.net'];
$ms->info = ['traffic_type'=>'Forwarded'];
Cache::flush();
$management->run($queued['operation_id'], $driver);
same('delegation_changed', DnsChanges::status($user, $d->id, $ref)['reason'], 'The delegation changed after planning');
$ms->ns = $nameservers;
$ms->info = [];
$ref = $key();
$queued = DnsChanges::submit($user, $d->id, $ref, $token);
$wire->records[0]['ttl']++;
$management->run($queued['operation_id'], $driver);
same('records_changed', DnsChanges::status($user, $d->id, $ref)['reason'], 'A change to the displayed TTL after admission stops dispatch');
same([], $wire->writes, 'Neither mismatch sent a write');

// A failed independent read cannot erase the registrar's acknowledgement.
$setup('checked-readback', [$a,$txt]);
ObservationRecords::save($d, ['dns'=>['state'=>'complete','records'=>$wire->records]], $clock->now(), $driver->observationCapabilities());
$ref = $key();
$queued = DnsChanges::submit($user, $d->id, $ref, DnsChanges::preview($user, $d->id, $old, $next)['token']);
$wire->answer = static function () use ($wire): void { $wire->fault = 'down'; };
Cache::flush();
same('uncertain', $management->run($queued['operation_id'], $driver)->state, 'Readback failed after acknowledgement');
same('sent', DnsChanges::status($user, $d->id, $ref)['state'], 'The recorded acknowledgement still proves the send');
$wire->fault = '';
$ms->ns = ['ns1.example.net','ns2.example.net'];
$ms->route = 'apibatch';
$management->reconcile($queued['operation_id'], $driver);
same('confirmed', DnsChanges::status($user, $d->id, $ref)['state'], 'Only a subsequent matching readback confirms the update');
same(['dnsUpdateRecord'], $wire->writes, 'Readback failure never repeats the update');

// Pass the caller separately from the owner. A role loaded by the caller is not authority.
$setup('checked-staff', [$a,$txt]);
ObservationRecords::save($d, ['dns'=>['state'=>'complete','records'=>$wire->records]], $clock->now(), $driver->observationCapabilities());
$dns = DomainChanges::Dns;
$reference = (string)Illuminate\Support\Str::uuid();
$input = ['before'=>$old,'after'=>$next];
$review = $dns->preview($staff, $user->id, $d->id, $input);
same([$staff->id,$user->id,$next['value']], [$review['actor_id'],$review['owner_id'],$review['change']['after']['value']], 'The preview is for this actor and customer');
$sendAs = static fn($actor) => $dns->submit($actor, $user->id, $d->id, $reference, $review['token']);
same('target_changed', $sendAs($user)['reason'], 'The customer cannot use a staff approval');
$role = $staff->role;
$rights = $role->permissions;
$revoke = static fn() => $role->newQuery()->whereKey($role->id)->update(['permissions'=>json_encode(['admin.domains.view'])]);
$restore = static fn() => $role->newQuery()->whereKey($role->id)->update(['permissions'=>json_encode($rights)]);
$revoke();
same(ChangeReason::Permission->value, $sendAs($staff)['reason'], 'A role change stops admission');
$restore();
$ms->during = $revoke;
same('permission_required', $sendAs($staff)['reason'], 'The writer checks staff again after planning');
same(0, $d->operations()->where('action','dns')->count(), 'No operation survived the refusal');
$restore();
$waiting = $sendAs($staff);
$op = $d->operations()->findOrFail($waiting['operation_id']);
same([$staff->id, $user->id], [$op->authorized_by, $op->policy['management']['checked_dns']['target'][2]], 'The operation records both people');
same($waiting, $dns->status($user, $user->id, $d->id, hash('sha256', $reference)), 'The customer can look up a staff edit');
same($waiting, $sendAs($staff), 'staff.checked-dns: A repeated approval returns its operation');
$ms->during = $revoke;
Cache::flush();
$management->run($op->id, $driver);
same([], $wire->writes, 'Revoking management before the seal prevents dispatch');
foreach ([Reader::Staff, Reader::Customer] as $reader) {
    $rowScope = domainHistory($d, $reader, 'dns')[0];
    same([$user->id,$d->id], [$rowScope['owner_id'],$rowScope['domain_id']], 'History scopes a label to the customer and domain');
    same(hash('sha256',$reference), $rowScope['reference'], 'The approved DNS change carries its host reference');
}
$viewer = staffUser(['admin.domains.view']);
$read = static fn($actor) => $dns->status($actor, $user->id, $d->id, $reference);
same(['refused','permission_required'], array_values(array_intersect_key($read($viewer), array_flip(['state','reason']))), 'View-only staff recover the recorded refusal');
Illuminate\Support\Facades\DB::table('domains_domains')->where('id', $d->id)->update(['user_id'=>$viewer->id,'authority_generation'=>$d->authority_generation + 1]);
same('not_owner', $read($user)['reason'], 'The old owner cannot recover the result after reassignment');
$past = $read($staff);
same([$op->id,'refused','permission_required'], [$past['operation_id'],$past['state'],$past['reason']], 'Staff can check an earlier generation after reassignment');
$role->newQuery()->whereKey($role->id)->update(['permissions'=>'[]']);
same('permission_required', $read($staff)['reason'], 'Losing view access closes historical lookup');
$nativeSuccessful = true;
echo "checked-dns-sequence-test.php passed\n";
