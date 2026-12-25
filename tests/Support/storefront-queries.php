<?php
// Cold reads adapted from Enom 6119f1c; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Models\{Price, SalesPolicy, Tld};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;

function storefrontMeasure(Closure $read): array
{
    Cache::flush(); DB::enableQueryLog(); DB::flushQueryLog();
    try { $result = $read(); $queries = DB::getQueryLog(); }
    finally { DB::disableQueryLog(); }
    foreach ($queries as $query) { expect(str_starts_with(strtolower($query['query']), 'select'), 'Public catalogue only reads the database'); }
    return [$result, count($queries)];
}

/** Cold eligibility checks deliberately bypass the display TTL after privileged/native mutations. */
function storefrontFreshEndings(Storefront $store): array
{
    Cache::flush(); return $store->endings();
}

function storefrontQueryChecks(array $fixture, Storefront $store): void
{
    extract($fixture);
    extract(storefrontCatalogueFixture($fixture, ['qnet', 'qorg', 'qxyz'], range(1, 10)));
    foreach (array_values($catalogueTlds) as $index => $tld) {
        storefrontFixtureEdit($fixturePorts,$tld,rule:storefrontFixtureRule((string)(20+10*$index),(string)(21+$index),(string)(22+$index)));
    }
    $before = $reads->calls;
    foreach($catalogueTlds as $tld){storefrontFixtureEdit($fixturePorts,$tld,['longest'=>1]);}
    [$one, $oneQueries] = storefrontMeasure(static fn () => storefrontFreshEndings($store));
    [$oneCheck, $oneCheckQueries] = storefrontMeasure(static fn () => $store->check('example.qnet'));
    foreach($catalogueTlds as $tld){storefrontFixtureEdit($fixturePorts,$tld,['longest'=>10]);}
    [$ten, $tenQueries] = storefrontMeasure(static fn () => storefrontFreshEndings($store));
    [$tenCheck, $tenCheckQueries] = storefrontMeasure(static fn () => $store->check('example.qnet'));
    same($before + 2, $reads->calls, 'Cold catalogue has no provider I/O; each explicit check has one availability read');
    $oneRows = array_column($one, null, 'tld'); $tenRows = array_column($ten, null, 'tld');
    foreach (array_keys($catalogueTlds) as $index => $ending) {
        $checked = $ending === 'qnet' ? $tenCheck : $store->check('example.'.$ending);
        same([1], $oneRows[$ending]['terms'], 'One-term public fixture');
        same(range(1, 10), $tenRows[$ending]['terms'], 'Ten-term public fixture');
        same('$'.(20 + 10 * $index).'.00', $tenRows[$ending]['register'], 'Cold acquisition price parity');
        same('$'.(21 + $index).'.00', $tenRows[$ending]['renew'], 'Cold annual renewal parity');
        same('$'.(22 + $index).'.00', $tenRows[$ending]['transfer'], 'Cold transfer parity');
        foreach (range(1, 10) as $term) {
            $strict = $store->offer($ending, 'register', $term);
            same($strict['price'], $checked['terms'][$term], 'Every term matches strict current-price resolution');
            same($strict['renew'], $tenRows[$ending]['renew'], 'Chosen offer reuses strict renewal price');
        }
        same($store->offer($ending, 'transfer', 1)['price'], $tenRows[$ending]['transfer'], 'Transfer matches strict current-price resolution');
    }
    same([1 => '$20.00'], $oneCheck['terms'], 'One-term check price parity');
    // Each term total is the first registration year plus renewal years at $21.00.
    same([1 => '$20.00', 2 => '$41.00', 3 => '$62.00', 4 => '$83.00', 5 => '$104.00',
        6 => '$125.00', 7 => '$146.00', 8 => '$167.00', 9 => '$188.00', 10 => '$209.00'], $tenCheck['terms'], 'Ten-term exact price parity');
    echo 'Cold catalogue reads: one term '.$oneQueries.', ten terms '.$tenQueries.'; check one '.$oneCheckQueries.', check ten '.$tenCheckQueries.".\n";
    expect($oneQueries > 0 && $tenQueries <= $oneQueries + 3 && $tenQueries <= 240, 'Cold catalogue query growth is bounded: '.$oneQueries.' / '.$tenQueries);
    expect($oneCheckQueries > 0 && $tenCheckQueries <= $oneCheckQueries + 1 && $tenCheckQueries <= 85, 'Interactive catalogue query growth is bounded: '.$oneCheckQueries.' / '.$tenCheckQueries);
    SalesPolicy::whereIn('tld', ['qorg', 'qxyz'])->update(['register_enabled' => false, 'transfer_enabled' => false]);
    [$single, $singleQueries] = storefrontMeasure(static fn () => storefrontFreshEndings($store));
    same(['com', 'qnet'], array_column($single, 'tld'), 'Single additional ending fixture');
    SalesPolicy::whereIn('tld', ['qorg', 'qxyz'])->update(['register_enabled' => true, 'transfer_enabled' => true]);
    echo 'Cold catalogue ending reads: one additional '.$singleQueries.', three additional '.$tenQueries.".\n";
    expect($tenQueries <= $singleQueries + 120, 'Incremental ending reads stay bounded');
    $annualPrice = $native->product($catalogueTlds['qnet'], 'register')->plans()->where('billing_period', 1)->sole()->prices()->sole();
    DB::table('prices')->where('id', $annualPrice->id)->update(['price' => '0.00']);
    // Zero first-year retail is never an offer, and the longer terms priced from that year close with it.
    same([], array_column(storefrontFreshEndings($store), null, 'tld')['qnet']['terms'], 'Matching zero retail is never an acquisition offer');
    $zeroCheck = $store->check('example.qnet'); expect(($zeroCheck['terms'] ?? []) === [] && !isset($zeroCheck['term']), 'Check refuses zero retail and the terms priced from it');
    commerceReject(static fn () => $store->offer('qnet', 'register', 1));
    DB::table('prices')->where('id', $annualPrice->id)->update(['price' => '20.00']);
    foreach (['register_enabled'] as $flag) {
        activeFixtureStops($fixturePorts,$catalogueTlds['qnet'],$flag==='enabled'?['register','renew','transfer']: [str_replace('_enabled','',$flag)]);
        $before = $reads->calls; $rows = array_column(storefrontFreshEndings($store), null, 'tld');
        if (in_array($flag, ['enabled', 'renew_enabled'], true)) { expect(!isset($rows['qnet']), 'Disabled '.$flag.' withdraws the ending'); }
        else {
            same($flag === 'register_enabled' ? [] : range(1, 10), $rows['qnet']['terms'], 'TLD action flags isolate registration');
            same($flag === 'transfer_enabled' ? null : '$22.00', $rows['qnet']['transfer'], 'TLD action flags isolate transfer');
        }
        same($before, $reads->calls, 'TLD flags are local catalogue inputs');
        $checked=$store->check('example.qnet');
        if($flag==='register_enabled'){
            expect(!array_key_exists('terms',$checked),'Check offers no disabled registration term, even when transfer remains selected');
            commerceReject(static fn()=>$store->offer('qnet','register',1));
        }else{same($flag === 'transfer_enabled' ? 'available' : 'held',$checked['status'],'Check reads current TLD '.$flag);}
        activeFixtureStops($fixturePorts,$catalogueTlds['qnet'],[]);
    }
    $rawIntent=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($catalogueTlds['qnet']->fresh()->catalogue_intent);
    $changedIntent=[...$rawIntent,'pricing_rule'=>storefrontFixtureRule('25.00','21.00','22.00')];
    $catalogueTlds['qnet']->fresh()->update(['catalogue_intent'=>json_encode($changedIntent),'catalogue_revision'=>(int)$catalogueTlds['qnet']->fresh()->catalogue_revision+1]);$before=$reads->calls;
    expect(!isset(array_column($store->endings(), null, 'tld')['qnet']), 'Unpublished rule change invalidates cold or warm rows');
    same('held', $store->check('example.qnet')['status'], 'Check refuses old rule proof');
    same($before, $reads->calls, 'Rule hold never reads availability');
    DB::table('domains_tlds')->where('id',$catalogueTlds['qnet']->id)->update(['catalogue_intent'=>json_encode($rawIntent)]);
    activeFixtureRepublish($fixturePorts,$fixtureClock,$catalogueTlds['qnet']);
    $policy = SalesPolicy::where('tld', 'qnet')->firstOrFail();
    $old = $store->offer('qnet', 'register', 1)['selection'];
    activeFixtureSeller($fixturePorts,'qnet', $policy->revision, $server->id, false, true);
    same([], array_column($store->endings(), null, 'tld')['qnet']['terms'], 'Current seller revision and action flags are read');
    activeFixtureSeller($fixturePorts,'qnet', $policy->revision + 1, $server->id, true, true);
    expect($store->offer('qnet', 'register', 1)['selection']->policyRevision > $old->policyRevision, 'Switch-back never reuses old seller revision');
    $freshSelection = $offers->display(['qnet'])['qnet']['register:1']['selection'];
    same($old->policyRevision + 2, $freshSelection->policyRevision, 'Display selection carries current seller revision');
    same($binding->fingerprint, $freshSelection->fingerprint, 'Display selection carries the selected account');
    $before = $reads->calls;
    DB::table('domains_tlds')->where('server_id',$binding->serverId)->increment('catalogue_revision');
    expect(!isset(array_column(storefrontFreshEndings($store), null, 'tld')['qnet']), 'Changed active offer revision invalidates cold publication proof');
    same('held', $store->check('example.qnet')['status'], 'Check independently requires current offer revision');
    same($before, $reads->calls, 'Revoked publication proof has no provider I/O');
    foreach (array_keys($catalogueTlds) as $ending) {
        $policy = SalesPolicy::where('tld', $ending)->firstOrFail();
        activeFixtureSeller($fixturePorts,$ending, $policy->revision, null, false, false);
    }
    Cache::flush();
}
