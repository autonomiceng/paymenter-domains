<?php
// MIT. See LICENSE.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-dns-form.php';

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\DnsChanges;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;

$setup('checked-dns', [$a, $txt]);
storefrontViews();
ObservationRecords::save($d, ['dns'=>['state'=>'complete','records'=>$wire->records]], $clock->now(), $driver->observationCapabilities());
$old = ['type'=>'A','name'=>'','value'=>'192.0.2.1'];
$next = ['type'=>'A','name'=>'','value'=>'192.0.2.2'];
$preview = static fn(?array $after) => DnsChanges::preview($user, $d->id, $old, $after);
$ref = $key();
$send = static fn(array $change) => DnsChanges::submit($user, $d->id, $ref, $change);
$status = static fn() => DnsChanges::status($user, $d->id, $ref);
same('other_steps_required', $preview(['type'=>'TXT','name'=>'','value'=>'new'])['reason'], 'Changing type here needs a delete and an add');
$change = $preview($next)['change'];
$delete = $preview(null)['change'];
same(300, $change['ttl_seconds'], 'An update keeps the existing TTL');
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
$back = DnsChanges::preview($user, $d->id, $next, $old)['change'];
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
$approved = DnsChanges::preview($user, $d->id, null, $add)['change'];
$dnsSend(['record'=>['type'=>'TXT','name'=>'new','value'=>'earlier']]);
$earlier = $latest();
same('queued', $earlier->state, 'The earlier page request is still unsent');
Server::whereKey($d->server_id)->update(['name'=>'Updated configuration']);
same('earlier_request', DnsChanges::submit($user, $d->id, $key(), $approved)['reason'], 'An approval cannot replace stale work');
same(['queued',$earlier->id], [$earlier->fresh()->state, $latest()->id], 'No retirement or new operation');
$dnsSend(['record'=>$add]);
same('management_retired', $earlier->fresh()->safe_code, 'The ordinary page still replaces that same request');
$nativeSuccessful = true;
echo "checked-dns-sequence-test.php passed\n";
