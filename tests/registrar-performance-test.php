<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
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
$render = static function () use ($staff, $enom): array {
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $page = Livewire::actingAs($staff)->test(RegistrarAccount::class, ['account' => $enom->server_id])->assertSuccessful();
        return [$page, DB::getQueryLog()];
    } finally {
        DB::disableQueryLog();
    }
};
$add(0, 20);
[, $small] = $render();
$add(20, 320);
[$page, $large] = $render();
same(count($small), count($large), 'Rendering with 300 more TLDs and domains stays within the same query budget as the small account');
$page->assertSee('321 of 321 read')->assertSee('$1,288.00');
// The balance row and its funding link share one forecast.
$balanceReads = count(array_filter($large, static fn (array $q): bool => str_contains($q['query'], 'select "balance_observation" from "domains_accounts"')));
same(1, $balanceReads, 'One balance and forecast per account page render');
$nativeSuccessful=true;
