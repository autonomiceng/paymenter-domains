<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/owner-records.php';
require_once __DIR__.'/Support/staff-panel.php';

use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\DomainChanges;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\EventRetention;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementPayload, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;

app()->instance(OwnedDomains::class, $owners);
app()->instance(OwnerPorts::class, $ports);
app()->instance(DomainManagement::class, $management);
[$d,$driver] = $holding(placeholderComFixtureName('checked-nameservers-placeholder.com'));
$kind = DomainChanges::Nameservers;
$inside = $state->ns;
$outside = ['ns1.example.net','ns2.example.net'];
$child = 'ns.'.$d->domain;
$preview = static fn($hosts, $actor = null) => $kind->preview($actor ?? $user, $user->id, $d->id, ['nameservers'=>$hosts]);
$send = static fn($ref, $token, $actor = null) => $kind->submit($actor ?? $user, $user->id, $d->id, $ref, $token);
$status = static fn($ref) => $kind->status($user, $user->id, $d->id, $ref);
$writes = static fn() => count(array_filter($state->calls, fn($call) => $call[0] === 'ModifyNS'));
$run = static function ($queued) use ($management, $driver): void {
    Cache::flush();
    $management->run($queued['operation_id'], $driver);
};
$save = static function () use ($state, $d, $driver, $clock): void {
    $families = [];
    foreach (['dns','srv','ds','glue'] as $family) {
        $families[$family] = ['state'=>'complete','records'=>$state->$family];
    }
    ObservationRecords::save($d->fresh(), $families, $clock->now(), $driver->observationCapabilities());
};
foreach ([[], [1,2], [$outside[0],$outside[0]], ["one.example.net\ntwo.example.net",$outside[0]], 'invalid'] as $invalid) {
    same('invalid_nameservers', $preview($invalid)['reason'], 'Only a list of valid distinct hostnames can be approved');
}
same('already_set', $preview(array_reverse($inside))['reason'], 'A reordered delegation needs no write');
same('records_unavailable', $preview($outside)['reason'], 'The whole zone that will stop serving is required');
$state->dns = [['name'=>'@','type'=>'MX','address'=>'.','mx_pref'=>0,'unsupported'=>true]];
$save();
$mail = $preview($outside)['change']['stop_serving'][0];
same(['.','0'], [$mail['value'],$mail['priority'] ?? null], 'A read-only null MX keeps its target and preference');
$state->dns = [
    ['type'=>'A','name'=>'www','address'=>'192.0.2.1','mx_pref'=>10],
    ['type'=>'TXT','name'=>'@','address'=>'v=spf1 -all','mx_pref'=>10],
    ['type'=>'MX','name'=>'@','address'=>'mail.example.net.','mx_pref'=>5],
];
$state->srv = [['service'=>'sip','protocol'=>'tcp','priority'=>1,'weight'=>5,'port'=>5060,'target'=>'sip.example.net.','host_id'=>501]];
$state->ds = [$ds];
$save();
same('nameservers_ds', $preview($outside)['reason'], 'Signed delegation cannot switch');
$state->ds = [];
$save();
same('nameservers_glue', $preview([$child,$outside[0]])['reason'], 'A child host needs glue first');
$state->glue = array_fill_keys([$child,'ns2.'.$d->domain,'ns3.'.$d->domain], '8.8.8.8');
$save();
same('other_steps_required', $preview(array_keys($state->glue))['reason'], 'The whole check and readback must fit in one preparation window');
$offer = $preview(['NS1.EXAMPLE.NET.',$outside[1]]);
same('preview', $offer['state'], 'A known zone can move outside');
$view = $offer['change'];
same([$inside,$outside,false,true,[]], [$view['before'],$view['after'],$view['before_external'],$view['after_external'],$view['start_serving']],
    'The current and new hosts are exact and the destination inventory is unknown');
same(['MX','TXT','A','SRV'], array_column($view['stop_serving'], 'type'), 'domain.checked-nameservers: All records that stop serving appear with mail first');
same(['5','5060'], [$view['stop_serving'][0]['priority'],$view['stop_serving'][3]['port']], 'Mail preference and SRV port are visible');
$mixed = $preview([$inside[0],$outside[0]])['change'];
same([[$inside[0]],true,4,[]], [$mixed['after_local'],$mixed['after_external'],count($mixed['still_serving']),$mixed['stop_serving']],
    'A mixed delegation keeps the shop records on one host and marks the other host unseen');
$token = $offer['token'];
$ref = $key();
same('invalid_preview', DomainChanges::Dns->submit($user, $user->id, $d->id, $ref, $token)['reason'], 'A switch token cannot edit a record');
$state->dns[0]['address'] = '192.0.2.2';
$save();
same('records_changed', $send($ref, $token)['reason'], 'Even another saved record affects the approved list');
same('no_request', $status($ref)['reason'], 'No request was admitted');
same([], $state->calls, 'Preview and admission use only what the shop holds');
$state->dns[0]['address'] = '192.0.2.1';
$state->glue = [$child=>'8.8.8.8'];
$save();

foreach (['ds'=>'nameservers_ds','glue'=>'nameservers_glue','srv'=>'records_changed','ns'=>'delegation_changed','during'=>'records_changed'] as $field=>$reason) {
    $proposal = $preview($field === 'glue' ? [$child,$outside[1]] : $outside);
    same('preview', $proposal['state'], 'Complete switch evidence for '.$field);
    $queued = $send($ref = $key(), $proposal['token']);
    same('waiting', $queued['state'], 'Queue one switch for '.$field);
    same('earlier_request', $preview($outside)['reason'], 'A change under way prevents a new approval');
    $old = $state->$field;
    if ($field === 'during') {
        $state->during = static function () use ($state,$save): void {
            $state->dns[0]['address'] = '192.0.2.2';
            $save();
            $state->dns[0]['address'] = '192.0.2.1';
        };
    } elseif ($field === 'srv') { $state->srv[0]['port']++; }
    else { $state->$field = match ($field) { 'ds'=>[$ds], 'glue'=>[], 'ns'=>$outside }; }
    $run($queued);
    $stopped = $status($ref);
    same(['refused',$reason,0], [$stopped['state'],$stopped['reason'],$writes()], 'No send after a change to '.$field);
    same($stopped, $send($ref, $proposal['token']), 'Replay keeps the refusal');
    $state->$field = $old;
    $save();
}

$editor = staffUser(['admin.domains.view','admin.domains.manage']);
$token = $preview($outside, $editor)['token'];
same('target_changed', $send($key(), $token)['reason'], 'The customer cannot use a staff approval');
$queue = $send($ref = $key(), $token, $editor);
$state->during = static fn() => $editor->role->update(['permissions'=>['admin.domains.view']]);
$run($queue);
same(['permission_required',0], [$status($ref)['reason'],$writes()], 'An admitted staff change still needs permission to send');
$editor->role->update(['permissions'=>['admin.domains.view','admin.domains.manage']]);
$queue = $send($ref = $key(), $token, $editor);
same($queue, $send($ref, $token, $editor), 'A lost response cannot duplicate the queue item');
same('reference_conflict', DomainChanges::Dns->status($user, $user->id, $d->id, $ref)['reason'], 'Status checks the kind');
$run($queue);
$confirmed = $status($ref);
$finished = $ref;
same(['confirmed',$outside,1], [$confirmed['state'],$state->ns,$writes()], 'The registrar readback confirms one change');
same($confirmed, $send($ref, $token, $editor), 'A duplicate after readback needs no new inventory or write');
$entry = domainHistory($d->fresh(), Reader::Staff, 'nameservers')[0];
same([$ref,$user->id,$d->id,$editor->first_name.' '.$editor->last_name],
    [$entry['reference'],$entry['owner_id'],$entry['domain_id'],$entry['who']], 'History keeps both people and the request');
$save();
$back = $preview($inside)['change'];
same([true,false,4,[]], [$back['before_external'],$back['after_external'],count($back['start_serving']),$back['stop_serving']],
    'Coming back puts the saved zone into use without asserting what the other provider served');

// A second move between two outside providers needs neither provider's zone.
ObservationRecords::save($d->fresh(), [], $clock->now(), $driver->observationCapabilities());
$move = $preview(['ns3.example.net','ns4.example.net']);
same([true,true,[],[]], [$move['change']['before_external'],$move['change']['after_external'],$move['change']['stop_serving'],
    $move['change']['start_serving']], 'Neither external list can be seen');
$queue = $send($ref = $key(), $move['token']);
$state->fault = 'ModifyNS';
$run($queue);
same(['unknown',2], [$status($ref)['state'],$writes()], 'A lost send result stays unknown');
$state->fault = '';
$calls = $state->calls;
EventRetention::tick($clock->now()->modify('+4 years')->getTimestamp());
$absent = $key();
$rows = DomainChanges::statuses($user, array_map(static fn($key) =>
    ['kind'=>'nameservers','domain_id'=>$d->id,'reference'=>$key], [$finished,$ref,$absent]));
same([$confirmed,$status($ref)], [$rows[$finished],$rows[$ref]], 'Confirmed and unresolved sends both survive the retention sweep');
same(['unknown',null,$queue['operation_id'],'no_request',null],
    [$rows[$ref]['state'],$rows[$ref]['reason'],$rows[$ref]['operation_id'],$rows[$absent]['reason'],$rows[$absent]['operation_id']],
    'A lost reply keeps its request, distinct from a reference that never reached the writer');
same($status($ref), $send($ref, $move['token']), 'Duplicate submission recovers only the unresolved outcome');
same($calls, $state->calls, 'Status and replay perform no registrar reads or writes');
$run($queue);
same(2, $writes(), 'The worker never sends the unknown change again');
$state->ns = $move['change']['after'];
$management->reconcile($queue['operation_id'], $driver);
same(['confirmed',2], [$status($ref)['state'],$writes()], 'Readback alone can resolve the missing reply');

$save();
$offer = $preview($inside);
$queue = $send($ref = $key(), $offer['token']);
$state->afterWrite = static function () use ($state): void { $state->ns = ['dns3.name-services.com','dns4.name-services.com']; };
$run($queue);
same(['unknown',3], [$status($ref)['state'],$writes()], 'Different hosts serving the same zone cannot prove an exact replacement');
$state->ns = $inside;
$management->reconcile($queue['operation_id'], $driver);
same(['confirmed',3], [$status($ref)['state'],$writes()], 'Only the approved set confirms on readback');

// Quad9 resolver addresses are compared offline. No queries are sent.
$state->glue[$child] = '2620:fe::fe';
$save();
$hosts = [$child,$outside[1]];
$switch = $preview($hosts);
same('preview', $switch['state'], 'A child nameserver with IPv6 glue can be approved');
$state->glue[$child] = '2620:FE::9';
$run($send($ref = $key(), $switch['token']));
same(['nameservers_glue',3], [$status($ref)['reason'],$writes()], 'A different IPv6 address stops the switch');
$state->glue[$child] = '2620:00fe:0000:0000:0000:0000:0000:00fe';
$save();
$queued = $send($ref = $key(), $switch['token']);
same('waiting', $queued['state'], 'Expanding the same saved IPv6 address keeps the approval current');
$state->glue[$child] = '2620:FE::FE';
$run($queued);
same(['confirmed',4,$hosts], [$status($ref)['state'],$writes(),$state->ns], 'An uppercase reply for the approved IPv6 address allows one switch');

// The ordinary editor can queue work after the preview, before the checked admission.
$save();
$old = $preview($outside);
$records = $state->dns;
$records[0]['address'] = '192.0.2.3';
$pending = $submit($d, $driver, 'dns', ['records'=>$records, 'preimage_digest'=>ManagementPayload::digest($state->dns)]);
$ref = $key();
same(['earlier_request','earlier_request','no_request','queued'], [$preview($outside)['reason'],$send($ref, $old['token'])['reason'],
    $status($ref)['reason'],$pending->fresh()->state], 'A pending record edit cannot be displaced by a nameserver approval');
$nativeSuccessful = true;
echo "Checked nameservers passed.\n";
