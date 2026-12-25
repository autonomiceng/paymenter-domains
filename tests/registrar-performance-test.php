<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LocalAccountEnrollment;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;
$registrarsPart='performance';require __DIR__.'/Support/registrar-pages.php';
$nativeSuccessful=false;
// Grow both tables past the old read chunks while keeping the same mix of forecast and alert rows.
$domainSeed = (array) DB::table('domains_domains')->where('id', $domain->id)->first();
$tldSeed = (array) DB::table('domains_tlds')->where('id', $tlds[0]->id)->first();
$policySeed = (array) DB::table('domains_sales_policies')->where('tld', 'com')->first();
unset($domainSeed['id'], $tldSeed['id'], $policySeed['id']);
$add = static function (int $start, int $end) use ($domainSeed, $tldSeed, $policySeed, $user): void {
    DB::transaction(static function () use ($start, $end, $domainSeed, $tldSeed, $policySeed, $user): void {
        for ($i = $start; $i < $end; $i++) {
            $ending = 'fixture'.chr(97 + intdiv($i, 26)).chr(97 + $i % 26);
            DB::table('domains_tlds')->insert([...$tldSeed, 'tld' => $ending]);
            DB::table('domains_sales_policies')->insert([...$policySeed, 'tld' => $ending]);
            $serviceId = DB::table('services')->insertGetId(['user_id' => $user->id, 'currency_code' => 'USD', 'price' => '10.00', 'status' => 'active']);
            $name = 'scale-'.$i;
            DB::table('domains_domains')->insert([...$domainSeed, 'domain' => $name.'.com', 'sld' => $name,
                'service_id' => $serviceId, 'reservation_name' => $name.'.com', 'billing_managed' => true,
                'provider_expires_at' => $i % 2 === 0 ? $domainSeed['provider_expires_at'] : null]);
        }
    });
};
$render = static function ($actor, int $server): array {
    app()->forgetScopedInstances(); // Each measurement is its own request.
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $page = Livewire::actingAs($actor)->test(RegistrarAccount::class, ['account' => $server])->assertSuccessful();
        return [$page, DB::getQueryLog()];
    } finally {
        DB::disableQueryLog();
    }
};
$add(0, 20);
[, $small] = $render($staff, (int) $enom->server_id);
$add(20, 320);
[$page, $large] = $render($staff, (int) $enom->server_id);
same(count($small), count($large), 'Rendering with 300 more TLDs and domains stays within the same query budget as the small account');
$page->assertSee('$1,288.00');
// The balance row and its funding link share one forecast.
$balanceReads = count(array_filter($large, static fn (array $q): bool => str_contains($q['query'], 'select "balance_observation" from "domains_accounts"')));
same(1, $balanceReads, 'One balance and forecast per account page render');

// Paid transfer refusals remain open for staff until the return is recorded. Vary the number of
// candidates with the same account, role and runtime so each render reads the same settings.
$addRefusals = static function (int $start, int $end) use ($silo, $user): void {
    for ($i = $start; $i < $end; $i++) {
        $binding = ['server_id' => $silo->server_id, 'registrar_key' => $silo->registrar_key,
            'account_fingerprint' => $silo->account_fingerprint];
        $serviceId = DB::table('services')->insertGetId(['user_id' => $user->id, 'currency_code' => 'USD', 'price' => '10.00', 'status' => 'active']);
        $name = 'refund-scale-'.$i;
        $holding = Domain::create([...$binding, 'domain' => $name.'.com', 'sld' => $name, 'tld' => 'com',
            'status' => 'transfer_pending', 'service_id' => $serviceId, 'user_id' => $user->id]);
        Operation::create([...$binding, 'domain_id' => $holding->id, 'service_id' => $serviceId,
            'authority_generation' => $holding->authority_generation, 'operation_key' => $name, 'action' => 'transfer',
            'state' => 'rejected', 'funding_basis' => 'paid_invoice', 'safe_code' => TransferRejections::CODE,
            'payload' => [], 'policy' => [], 'cost' => []]);
    }
};
$addRefusals(0, 4);
[$siloPage, $fewRefusals] = $render($admin, (int) $silo->server_id);
$siloPage->assertSee('4 open');
$addRefusals(4, 34);
[$siloPage, $manyRefusals] = $render($admin, (int) $silo->server_id);
$siloPage->assertSee('34 open');
$closeQueries = static fn (array $queries): int => count(array_filter($queries,
    static fn (array $query): bool => in_array(OperationWriter::CLOSE_AUTHORITY, $query['bindings'], true)));
same($closeQueries($fewRefusals), $closeQueries($manyRefusals), 'Rendering status counts reads refund evidence in batches');
expect(count($manyRefusals) <= count($fewRefusals), 'The page uses no additional queries for more refund candidates');

$markerReads = static fn (array $queries): int => count(array_filter($queries,
    static fn (array $query): bool => in_array(LocalAccountEnrollment::KEY, $query['bindings'], true)));
$reads = $markerReads($manyRefusals);
echo "NameSilo enrollment setting queries in the account render: $reads\n";
expect($reads > 0 && $reads <= 24, 'The NameSilo render reuses verified enrollment when reading its features');
$roleReads = count(array_filter($manyRefusals, static fn (array $query): bool => str_contains($query['query'], 'from "roles"')));
echo "Staff role queries in the account render: $roleReads\n";
expect($roleReads <= 1, 'The NameSilo render reuses its staff role across control visibility checks');

$nativeSuccessful=true;
