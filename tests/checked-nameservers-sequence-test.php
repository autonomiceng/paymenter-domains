<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';

use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\DomainChanges;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;

$caa['address'] = '1:future:ca.example.com';
$other = array_replace($a, ['record_id'=>'second','address'=>'192.0.2.2']);
$off = array_replace($srv, ['record_id'=>'off','name'=>'_submission._tcp','address'=>'0:0:.','mx_pref'=>0]);
$savedOff = array_replace($off, ['mx_pref'=>10]) + ['priority'=>0,'weight'=>0,'port'=>0,'target'=>'.'];
$setup('checked-switch', [$a,$txt,$caa,$srv,$other,$off]);
$kind = DomainChanges::Nameservers;
$after = ['ns1.example.net','ns2.example.net'];
$ms->info = ['traffic_type'=>'Custom DNS'];
$records = [$a,$txt,$caa,$savedSrv,$other,$savedOff];
$save = static function ($forward, bool $reverse = false) use ($d,$clock,$driver,$records): void {
    ObservationRecords::save($d->fresh(), [
        'dns'=>['state'=>'complete','records'=>$reverse ? array_reverse($records) : $records],
        'settings'=>['flags'=>['state'=>'complete','facts'=>['forwarding'=>$forward]]],
    ], $clock->now(), $driver->observationCapabilities());
};
$preview = static fn() => $kind->preview($user, $user->id, $d->id, ['nameservers'=>$after]);
$queue = static fn($ref,$offer) => $kind->submit($user, $user->id, $d->id, $ref, $offer['token']);
$status = static fn($ref) => $kind->status($user, $user->id, $d->id, $ref);
$writes = static fn() => count(array_filter($ms->calls, fn($call) => $call[0] === 'changeNameServers'));
$run = static function ($queued) use ($driver,$management): void {
    Cache::flush();
    $management->run($queued['operation_id'], $driver);
};
$save(true);
same('records_unavailable', $preview()['reason'], 'An unknown current forwarding destination needs a review');
$save('https://example.net/');
same('https://example.net/', $preview()['change']['forwarding'], 'A redirect that depends on this zone is visible');
$save(false);
$offer = $preview();
same('preview', $offer['state'], 'The complete saved zone can be reviewed');
$rows = $offer['change']['stop_serving'];
same(['TXT','A','A','CAA','SRV','SRV'], array_column($rows, 'type'), 'Read-only and service records are included');
same([3600,300,300,600,900,900], array_column($rows, 'ttl_seconds'), 'Each row retains its own TTL');
same(['future','5060',[]], [$rows[3]['tag'],$rows[4]['port'],array_column($rows,'record_id')], 'Record fields are visible and internal identifiers stay private');
same(['submission','.','0'], [$rows[5]['service'],$rows[5]['value'],$rows[5]['port']], 'An unavailable service keeps its root target');
foreach (['missing'=>'records_unavailable','ttl'=>'records_changed','id'=>'records_changed','forward'=>'records_changed','ds'=>'nameservers_ds'] as $case=>$reason) {
    $queued = $queue($ref = $key(), $offer);
    same('waiting', $queued['state'], 'The switch enters the ordinary queue');
    if ($case === 'missing') { $wire->fault = 'missing'; }
    if ($case === 'ttl') { $wire->records[2]['ttl']++; }
    if ($case === 'id') { $wire->records[2]['record_id'] = 'replacement'; }
    if ($case === 'forward') { $ms->info = ['traffic_type'=>'Forwarded','forward_url'=>'https://example.net/']; }
    if ($case === 'ds') { $wire->ds = [['keyTag'=>'27578','algorithm'=>'13','digestType'=>'2','digest'=>str_repeat('A',64)]]; }
    $run($queued);
    $result = $status($ref);
    same(['refused',$reason,0], [$result['state'],$result['reason'],$writes()], 'The fresh '.$case.' evidence differs');
    $wire->fault = '';
    $wire->records[2] = $caa;
    $ms->info = ['traffic_type'=>'Custom DNS'];
    $wire->ds = [];
}
$save(false, reverse:true);
same($rows, $preview()['change']['stop_serving'], 'The same set always appears in the same order');
$queued = $queue($ref = $key(), $offer);
same('waiting', $queued['state'], 'The approval is still current after a saved list reorders');
$wire->records = array_reverse($wire->records);
$run($queued);
same(['confirmed',1,$after,[]], [$status($ref)['state'],$writes(),$ms->ns,$wire->writes],
    'One delegation change leaves the stored zone alone');
same($status($ref), $queue($ref,$offer), 'The owner can recover the exact operation');
$nativeSuccessful = true;
echo "Checked indexed zone delegation passed.\n";
