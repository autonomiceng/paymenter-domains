<?php
// MIT. See LICENSE.
declare(strict_types=1);
$deferDomainsBootstrap = true;
require __DIR__.'/mariadb-bootstrap.php';
PHPUnit\TextUI\Configuration\Registry::init((new PHPUnit\TextUI\CliArguments\Builder)->fromParameters([]), PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration::create());

use App\Models\User;
use Illuminate\Support\Facades\{Artisan, DB, Queue, Schema};
use Paymenter\Extensions\Servers\Domains\Contracts\{DnsChanges, ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management;

$root = getenv('DNS_BARRIERS');
$phase = getenv('DNS_PHASE');
$case = getenv('DNS_CASE');
$prefix = getenv('SCHEMA_PREFIX');
expect(is_dir($root), 'Private barriers required');
if ($phase === 'seed') {
    Artisan::call('migrate', ['--force'=>true]);
    if ($prefix !== '') {
        foreach (Schema::getTableListing(DB::connection()->getDatabaseName(), false) as $table) { Schema::rename($table, $prefix.$table); }
    }
}
config(['database.connections.mysql.prefix'=>$prefix]);
DB::purge('mysql');
Schema::clearResolvedInstance('db.schema');
Queue::fake();
$zone = static fn(string $text) => ['dns'=>['state'=>'complete','records'=>[
    ['type'=>'A','name'=>'www','address'=>'192.0.2.1','mx_pref'=>10],
    ['type'=>'TXT','name'=>'mail','address'=>$text,'mx_pref'=>10],
]], 'srv'=>['state'=>'complete','records'=>[]]];
if ($phase === 'seed') {
    $installedFixture = true;
    $fixtureRegistrars = ['enom'];
    require __DIR__.'/management.php';
    [$d,$driver] = $holding(placeholderComFixtureName('checked-dns-lock-placeholder.com'),
        NameserverEvidence::observed(['dns1.name-services.com','dns2.name-services.com'], 'enom_getdns', $clock->now()));
    ObservationRecords::save($d, $zone('old'), $clock->now(), $driver->observationCapabilities());
    file_put_contents($root.'/domain', (string)$d->id);
    $nativeSuccessful = true;
    return;
}
require __DIR__.'/commerce.php';
require __DIR__.'/native-commerce.php';
require __DIR__.'/mariadb-commerce.php';
// Inspect the installed catalogue adapters instead of the checkout fixture's offer reader.
app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission::class);
app()->instance(ReadLimiter::class, new AccountReadBudget($clock));
app()->instance(RuntimePorts::class, $runtimePorts = new RuntimePorts);
$runtimePorts->registerInitialManagedRecordObservations(Runtime::initialManagedRecordObservations(...));
app()->instance(OwnerPorts::class, new OwnerPorts(static fn($binding)=>new Management($binding, static fn()=>throw new LogicException('No registrar calls'))));
app()->instance(DomainManagement::class, new DomainManagement($bindings, $clock));
app()->instance(OwnedDomains::class, new OwnedDomains($clock, app(OwnerPorts::class), app(DomainManagement::class)));
\Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::contract();
$d = Domain::findOrFail((int)file_get_contents($root.'/domain'));
$owner = User::findOrFail($d->user_id);
$reference = hash('sha256', $case);
$submit = static fn($approved) => DnsChanges::submit($owner, $d->id, $reference, $approved);
$wait = static function (Closure $ready): void {
    $end = mariadbClock()+20;
    while (!$ready()) {
        if (mariadbClock() > $end) { throw new RuntimeException('DNS writer did not reach its barrier.'); }
        usleep(150000);
    }
};
$file = $root.'/'.$case;
if ($phase === 'first') {
    $preview = DnsChanges::preview($owner, $d->id, ['type'=>'A','name'=>'www','value'=>'192.0.2.1'], ['type'=>'A','name'=>'www','value'=>'192.0.2.2']);
    same('preview', $preview['state'], 'A complete list can be edited');
    $block = static function () use ($file, $wait, $preview): void {
        same(1, DB::transactionLevel(), 'The first writer still holds its locks');
        file_put_contents($file.'.json', json_encode($preview['change'], JSON_THROW_ON_ERROR));
        $wait(static fn()=>is_file($file.'.connection'));
        $writer = (int)file_get_contents($file.'.connection');
        $wait(static fn()=>(int)DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.INNODB_LOCK_WAITS w'
            .' JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id'
            .' WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=CONNECTION_ID()', [$writer])->n > 0);
    };
    if ($case === 'sibling') {
        DB::transaction(static function () use ($d, $zone, $clock, $block): void {
            $held = Domain::whereKey($d->id)->lockForUpdate()->firstOrFail();
            ObservationRecords::save($held, $zone('new'), $clock->now(), app(OwnerPorts::class)->forDomain($held)->observationCapabilities());
            $block();
        });
    } else {
        Operation::created($block);
        $submit($preview['change']); // Exit after commit, before the application terminates or the caller receives an ID.
    }
    $nativeSuccessful = true;
    return;
}
$wait(static fn()=>is_file($file.'.json'));
$approved = json_decode(file_get_contents($file.'.json'), true, flags: JSON_THROW_ON_ERROR);
file_put_contents($file.'.connection', (string)DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
$result = $submit($approved);
$requests = $d->operations()->where('action','dns');
if ($case === 'sibling') {
    same(['refused','records_changed',0], [$result['state'],$result['reason'],$requests->count()], 'A sibling changed while the writer waited');
} else {
    same(['state'=>'waiting','reason'=>null,'operation_id'=>$requests->sole()->id], $result, 'Only one operation was admitted');
    same($result, DnsChanges::status($owner, $d->id, $reference), 'The committed request survives its caller');
}
echo json_encode(['complete'=>true,'case'=>$case])."\n";
$nativeSuccessful = true;
