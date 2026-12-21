<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Real Blade customer presentation cases.
declare(strict_types=1);
require_once __DIR__.'/reserved-fixtures.php';
use Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainSummary;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaryStrings;
(function (): void {
    require dirname(__DIR__, 2).'/Domains/routes/owned.php';
    storefrontViews();
    $data = storefrontData();
    $render = static fn ($rows, $test) => view('domains::pricing', ['rows' => $rows, 'guest' => true, 'testEnvironment' => $test])->render();
    foreach ([true, 'some', false] as $test) {
        $rows = $data['endings'];
        foreach ($rows as $i => &$row) { $row['terms'] = [1]; $row['testEnvironment'] = $test === true || ($test === 'some' && $i === 0); } unset($row);
        $html = $render($rows, $test); $dom = storefrontDom($html);
        same($test ? 1 : 0, $dom->query('//*[@class="domains-testbar"]')->length, 'D7 pricing banner presence: '.json_encode($test));
        // Only a mixed store tags its Test rows; an all-Test store's one notice covers them (Test mode ruling, Dec 17).
        same($test === 'some' ? 1 : 0, $dom->query('//tbody/tr/th/span[contains(concat(" ",@class," ")," domains-demo-tag--test ")]')->length, 'D7 pricing test tags match rows');
        $transfer = storefrontDom(view('domains::transfer', [...$data, 'endings' => $rows, 'results' => [], 'testEnvironment' => $test])->render());
        same($test === 'some' ? 1 : 0, $transfer->query('//output//*[@data-test-tag and not(@hidden) and normalize-space(.) != ""]')->length, 'D7 transfer price tags the selected Test offer only in a mixed store');
    }
    $rows = $data['endings']; $rows[0]['terms'] = [2]; $rows[1]['terms'] = []; $rows[1]['renew'] = null;
    $html = $render($rows, false); $dom = storefrontDom($html);
    same(\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label().' '.\Paymenter\Extensions\Servers\Domains\Presentation\Missing::ASK_FIRST, preg_replace('/\s+/', ' ', trim($dom->query('//td[@data-label="Renewal"]')->item(1)->textContent)), 'Missing renewal price says what to do next');
    $rows[1]['transfer'] = null; $rows[1]['transfersOn'] = true; $rows[2]['transfer'] = null; $rows[2]['transfersOn'] = false;
    $pricing = storefrontDom($render($rows, false));
    $cells = $pricing->query('//td[@data-label="Transfer"]');
    same(1, $pricing->query('.//a[@href="'.route('domains.domains.transfer', ['tld' => 'net']).'"]', $cells->item(1))->length,
        'A transfer with no online price leads to its request page');
    same(1, $pricing->query('.//*[@data-not-for-sale]', $cells->item(2))->length, 'A disabled transfer stays off');
    // The index describes the visible page, including filtered/empty pages, not hidden accounts.
    foreach ([[true, true], [true, false], [false, false], []] as $flags) {
        $dtos = [];
        foreach ($flags as $i => $flag) {
            $dtos[] = new \Paymenter\Extensions\Servers\Domains\Presentation\DomainSummary(reservedFixtureName('example-'.$i.'.example.com'), null, 'managed',
                'domain.registration.platform', ['domain.active'],
                \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaryStrings::all(), null, null, null, null, null,
                ['detail' => '/domains/'.$i], testEnvironment: $flag);
        }
        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(collect($dtos), count($dtos), 25);
        $html = view('domains::index', ['domains' => $paginator])->render(); $dom = storefrontDom($html);
        $tests = count(array_filter($flags));
        same(0, $dom->query('//*[@class="domains-testbar"]')->length, 'Owned list has no test banner');
        same($tests, $dom->query('//tbody/tr/td/span[contains(@class,"domains-demo-tag--test")]')->length, 'Owned list tags each test registration');
    }
    $emptyFiltered = view('domains::index', ['domains' => new \Illuminate\Pagination\LengthAwarePaginator([], 50, 25)])->render();
    same(0, storefrontDom($emptyFiltered)->query('//*[@class="domains-testbar"]')->length, 'D7 empty visible page ignores hidden totals');
    // One status pill per domain. Registration and renewal details have their own sections.
    $strings = DomainSummaryStrings::all();
    $dto = static fn (string $name, string $kind, string $registration, array $states, ?string $state = null) => new DomainSummary($name, null, $kind,
        $registration, $states, $strings, null, null, null, null, null, ['detail' => '/domains/'.$name], renewalOff: in_array('adopt.renewal_off', $states, true),
        statusState: $state);
    $rows = [
        'active-unchecked' => ['domain.registration.platform', ['domain.active'], 'Active', 'active'],
        'renewal-off' => ['domain.registration.platform', ['domain.active', 'adopt.renewal_off'], 'Active', 'active'],
        'held' => ['domain.registration.unknown', ['domain.review'], 'Under review', 'needs_review'],
        'known' => ['domain.registration.platform', ['domain.active', 'adopt.provenance'], 'Active', 'active'],
    ];
    $summaries = array_map(fn ($name) => $dto($name.'.example', 'managed', ...[...array_slice($rows[$name], 0, 2), $rows[$name][3]]), array_keys($rows));
    $html = view('domains::index', ['domains' => new \Illuminate\Pagination\LengthAwarePaginator($summaries,count($summaries),25)])->render();
    $dom = storefrontDom($html);
    $pills = static fn ($dom, $context = null) => array_map(fn ($span) => trim($span->textContent), iterator_to_array($dom->query('.//span[contains(@class,"domains-badge")] | .//td[@data-label="Status"]//*[@data-domains-tone]', $context ?? $dom->document->documentElement)));
    foreach (array_keys($rows) as $i => $name) {
        same([$rows[$name][2]], $pills($dom, $dom->query('//tbody/tr['.($i + 1).']')->item(0)), 'List row has one status pill: '.$name);
    }
    same('Status', trim($dom->query('//thead/tr/th[2]')->item(0)->textContent), 'List column is Status');
    // Notices stay notices; adoption and renewal state never become pills.
    $adopting = $dto('adopting.example', 'managed', 'domain.registration.platform', ['adopt.pending', 'adopt.provenance', 'domain.active'], 'adoption_pending');
    $adoptingList = storefrontDom(view('domains::index', ['domains' => new \Illuminate\Pagination\LengthAwarePaginator([$adopting], 1, 25)])->render());
    same(['Under review'], $pills($adoptingList, $adoptingList->query('//tbody/tr')->item(0)), 'Pending outranks active');
    $offRow = $dom->query('//tbody/tr[td/a[normalize-space()="renewal-off.example"]]')->item(0);
    same('Off', trim($dom->query('td[@data-label="Auto-renew"]', $offRow)->item(0)->textContent), 'Renewal column says Off');
    same(0, substr_count($offRow->textContent, 'Auto-renew off'), 'Index row leaves Off to the Renewal column');
    $pendingOff = new DomainSummary('pending-off.example', null, 'managed', 'domain.registration.unknown', ['adopt.pending', 'adopt.renewal_off'], $strings, null, null, null, null, null, ['detail' => '/domains/pending-off.example'], renewalOff: true);
    $pendingRow = storefrontDom(view('domains::index', ['domains' => new \Illuminate\Pagination\LengthAwarePaginator([$pendingOff], 1, 25)])->render())->query('//tbody/tr')->item(0);
    expect(!$pendingOff->renewalOffShown(), 'Pending verification never counts as a shown renewal off');
    same('On', trim($pendingRow->getElementsByTagName('td')->item(3)->textContent), 'Pending row Renewal column: the Under review pill explains the wait');
    same(0, substr_count($pendingRow->textContent, 'Auto-renew off'), 'Pending row never says Auto-renew off');
    foreach ([true, 'some', false] as $test) {
        $search = storefrontData(); $search['testEnvironment'] = $test;
        // The second name is an available suggestion tile; the rest are suggestions that stay hidden.
        $search['results'][1] = [...$search['results'][0], 'domain' => 'example.net', 'sld' => 'example', 'tld' => 'net'];
        // In the mixed store the suggestion tile is the Test item, so its tag and accessible description are checked.
        foreach ($search['results'] as $i => &$row) { $row['testEnvironment'] = $test === true || ($test === 'some' && $i === 1); } unset($row);
        $html = view('domains::search', $search)->render(); $dom = storefrontDom($html);
        same($test ? 1 : 0, $dom->query('//*[@class="domains-testbar"]')->length, 'D7 search all/some/none banner');
        same($test === 'some' ? 1 : 0, $dom->query('//li[@data-domains-result]//*[normalize-space(text()[1])="Test"]')->length, 'D7 search tags only test results in a mixed store');
        $described = $dom->query('//li[@data-domain="example.net"]//button/@aria-describedby')->item(0)?->value;
        same($test === 'some' ? 'domains-tile-example-net-price domains-tile-example-net-test' : 'domains-tile-example-net-price', $described, 'D7 Test tile describes its tag only in a mixed store');
        same($test === 'some' ? 1 : 0, $dom->query('//*[@id="domains-tile-example-net-test"][contains(normalize-space(), "Test")]')->length, 'D7 Test tile carries its tag only in a mixed store');
    }
    $html = view('domains::partials.result', ['result' => [...$data['results'][0], 'testEnvironment' => true], 'testEnvironment' => 'some'])->render();
    same(1, storefrontDom($html)->query('//li[@data-domains-result]//*[normalize-space(text()[1])="Test"]')->length, 'D7 standalone AJAX partial in a mixed store retains test label');
})();
