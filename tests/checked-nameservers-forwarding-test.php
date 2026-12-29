<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';

use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\DomainChanges;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;

$setup('checked-forward', [], ['ns1.namesilo.com','ns2.namesilo.com']);
$wire->fault = 'down';
$url = 'https://example.net/';
$ms->info = ['traffic_type'=>'Forwarded','forward_url'=>$url];
$kind = DomainChanges::Nameservers;
$save = static function ($forward) use ($d,$clock,$driver): void {
    ObservationRecords::save($d->fresh(), [
        'settings'=>['flags'=>['state'=>'complete','facts'=>['forwarding'=>$forward]]],
    ], $clock->now(), $driver->observationCapabilities());
};
$preview = static fn() => $kind->preview($user, $user->id, $d->id, ['nameservers'=>['ns1.example.net','ns2.example.net']]);
$save($url);
$offer = $preview();
$view = $offer['change'];
same([true,true,[],$url], [$view['before_external'],$view['after_external'],$view['stop_serving'],$view['forwarding']],
    'The registrar redirect ends even when neither zone is visible');
$queue = static fn($ref) => $kind->submit($user, $user->id, $d->id, $ref, $offer['token']);
$status = static fn($ref) => $kind->status($user, $user->id, $d->id, $ref);
$writes = static fn() => count(array_filter($ms->calls, fn($call) => $call[0] === 'changeNameServers'));
$save(true);
same('records_unavailable', $preview()['reason'], 'The owner needs the actual redirect destination');
$save('https://example.org/');
same('records_changed', $queue($key())['reason'], 'A changed saved destination stops admission');
$save($url);
$ms->info['forward_url'] = 'https://example.org/';
$queued = $queue($ref = $key());
Cache::flush();
$management->run($queued['operation_id'], $driver);
same(['records_changed',0], [$status($ref)['reason'],$writes()], 'A different live destination stops the send');
$ms->info['forward_url'] = $url;
$queued = $queue($ref = $key());
Cache::flush();
$management->run($queued['operation_id'], $driver);
same(['unknown',1], [$status($ref)['state'],$writes()], 'New hosts alone cannot confirm that forwarding ended');
$ms->info = ['traffic_type'=>'Custom DNS'];
$ms->route = 'apibatch';
Cache::flush();
$management->reconcile($queued['operation_id'], $driver);
same(['confirmed',1], [$status($ref)['state'],$writes()], 'Readback confirms both effects without sending again');
$nativeSuccessful = true;
echo "Checked forwarding on delegation passed.\n";
