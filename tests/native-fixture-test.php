<?php
// Synthetic native harness probe only; no Domains entry point is installed.
declare(strict_types=1);
// This probe verifies the real upstream migrations, including runs that reuse their snapshot.
putenv('PAYMENTER_TEST_DATABASE');
require __DIR__.'/native-app.php';
if (in_array('--fail-after-boot', $argv, true)) { throw new RuntimeException('synthetic native failure'); }

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{RuntimeComposition, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;

foreach (['users', 'services', 'invoices', 'invoice_items', 'invoice_transactions', 'settings'] as $table) {
    expect(Schema::hasTable($table), 'Native migration missing: '.$table);
}
$user = App\Models\User::create(['email' => 'fixture@example.invalid', 'password' => bcrypt('synthetic')]);
same('fixture@example.invalid', App\Models\User::findOrFail($user->id)->email, 'Native model readback');
try {
    DB::transaction(static function (): void {
        App\Models\User::create(['email' => 'rollback@example.invalid', 'password' => bcrypt('synthetic')]);
        throw new RuntimeException('synthetic rollback');
    });
} catch (RuntimeException $error) {
    same('synthetic rollback', $error->getMessage(), 'Transaction refusal');
}
same(1, App\Models\User::count(), 'Native transaction rolled back');
$keptRead = static fn (): array => (array) DB::selectOne('select * from fixture_kept');
DB::unprepared('create table fixture_kept (old integer); insert into fixture_kept values (1)');
same(['old' => 1], $keptRead(), 'First read');
DB::connection()->getPdo()->exec('alter table fixture_kept rename column old to new');
same(['new' => 1], $keptRead(), 'A repeated read sees a schema change made outside the connection');
DB::unprepared('drop table fixture_kept');
expect(!class_exists('Paymenter\\Extensions\\Servers\\Domains\\Domains', false), 'Foundation has no entry point');
try { Illuminate\Support\Facades\Http::setHandler(static function (): never { throw new RuntimeException('Synthetic terminal handler should not run'); })->get('https://example.invalid'); expect(false, 'Stray HTTP escaped fixture'); }
catch (Illuminate\Http\Client\StrayRequestException) { /* expected */ }
// Observations decide whether an order already reached the registrar, so a reader bound to another account closes the runtime.
$codecClock=new class implements \Paymenter\Extensions\Servers\Domains\Contracts\Clock {
    public function now():DateTimeImmutable{return new DateTimeImmutable('2026-11-04T12:00:00+00:00');}
};
$codecBinding=new AccountBinding('enom',1,Environment::Test,'synthetic-uid');
$codecCalls=0;$noWire=static function()use(&$codecCalls):never{$codecCalls++;throw new RuntimeException('No provider access');};
$codecManagement=new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($codecBinding,$noWire);
$codecForeign=new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Management(new AccountBinding('namesilo',2,Environment::Test,'other'),$noWire);
$codecAccount=new Account(['registrar_key'=>'enom','server_id'=>1,'environment'=>'test','stable_identity'=>'synthetic-uid',
    'account_fingerprint'=>$codecBinding->fingerprint]);
$codecAccepted=static function($reader)use($codecBinding,$codecClock,$codecManagement,$noWire,$codecAccount):bool{
    $composition=RuntimeComposition::make($codecBinding,new AccountBindings(new RegistrarRegistry),$codecClock,new WriteFeatures,
        new WriteAcceptance($codecBinding),new RenewalAcceptance($codecBinding),new TransferPrecheck(new Rdap($noWire)),
        new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration($codecBinding,$noWire),
        new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Transfer($codecBinding,$noWire),$noWire,$codecManagement,observationReader:$reader);
    $ports=new RuntimePorts;$ports->register($codecBinding->fingerprint,static fn()=>$composition);
    return $ports->accepted($codecAccount);
};
expect($codecAccepted($codecManagement),'A reader bound to the account keeps runtime acceptance');
expect(!$codecAccepted($codecForeign),'Foreign reader binding closes runtime acceptance');
same(0,$codecCalls,'Local reader contracts never reach a provider');
echo "Native fixture: pinned upstream migrations, model, rollback and HTTP guard passed; no Domains install.\n";

$nativeSuccessful = true;
