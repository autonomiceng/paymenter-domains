<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Real Blade with synthetic customer DTOs, no provider I/O.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/storefront.php';
require dirname(__DIR__).'/Domains/routes/web.php';
require dirname(__DIR__).'/Domains/routes/owned.php';

use Illuminate\Pagination\LengthAwarePaginator;
use Paymenter\Extensions\Servers\Domains\Presentation\{DnsPage, DomainSummary, OwnedDomain};
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord;

storefrontViews();
$out = $argv[1];
expect(is_dir($out), 'Output directory required');
$domain = new OwnedDomain('example.com', 'Active', 'ok', '2027-10-01', 'On', '$14.00',
    ['show' => '/domains/1'], [], ['contacts' => false, 'required' => false], [], [], false);
$registration = storefrontData();
$registration['endings'][] = [...$registration['endings'][0], 'tld' => 'test'];
// The typed name fails once, then offers 1 to 3 years; one suggestion is available, one taken and one never answers.
$typed = [...$registration['results'][0], 'domain' => 'example.net', 'sld' => 'example', 'tld' => 'net',
    'term' => 1, 'facts' => storefrontTermFacts([1 => '12.00', 2 => '26.00', 3 => '40.00'])];
$suggested = [
    [...$typed, 'domain' => 'example.org', 'tld' => 'org', 'facts' => storefrontTermFacts([1 => '12.00'])],
    [...$typed, 'domain' => 'example.example', 'tld' => 'example', 'status' => 'taken'],
    [...$typed, 'domain' => 'retry.test', 'sld' => 'retry', 'tld' => 'test'],
];
$registration['results'] = array_map(static fn (array $offer) => [...$offer, 'status' => 'idle'], [$typed, ...$suggested]);
$answers = [];
foreach ([$typed, ...$suggested] as $offer) {
    $answers[$offer['domain']] = view('domains::partials.result', ['result' => $offer])->render();
    $answers['tile:'.$offer['domain']] = ['status' => $offer['status'], 'html' => view('domains::partials.result', ['result' => $offer, 'tile' => true])->render()];
}
foreach (['com', 'test'] as $ending) {
    $offer = [...$typed, 'domain' => 'example.'.$ending, 'tld' => $ending];
    $answers[$offer['domain']] = view('domains::partials.result', ['result' => $offer])->render();
    $answers['tile:'.$offer['domain']] = ['status' => 'available', 'html' => view('domains::partials.result', ['result' => $offer, 'tile' => true])->render()];
}
$replace = ['name' => 'example.com', 'id' => 41, 'term' => 1, 'price' => '$10.99', 'compare' => 1099,
    'facts' => storefrontTermFacts([1 => '10.99'])];
$offers = [[...$typed, 'facts' => storefrontTermFacts([1 => '1.99', 2 => '12.98', 3 => '23.97'])], $suggested[0]];
$replacement = [...$registration, 'replace' => $replace, 'results' => array_slice($registration['results'], 0, 2)];
writeRenderArtifact($out.'/replace.html', view('domains::search', $replacement)->render());
writeRenderArtifact($out.'/replace-retry.html', view('domains::search', [...$replacement, 'replacementTerm' => 3])->render());
foreach ($offers as $index => $offer) {
    $answers['replace:'.$offer['domain']] = view('domains::partials.result', ['replace' => $replace, 'result' => $offer, 'tile' => $index > 0])->render();
}
$transfer = storefrontData();
$checked = [...$transfer['results'][1], 'domain' => 'example.com', 'sld' => 'example', 'transferPage' => true, 'price' => '$11.00'];
$answers['transfer:example.com'] = ['status' => $checked['status'], 'html' => view('domains::partials.result', ['result' => $checked])->render()];
writeRenderArtifact($out.'/registration-results.json', json_encode($answers, JSON_THROW_ON_ERROR));
$ended = new DomainSummary('ended.example', null, 'managed', 'domain.registration.unknown', [], [], null, null, null, null,
    ['detail' => '/domains/1'], statusState: 'cancelled');
$cases = [
    'partials.client-script' => [],
    'index' => ['domains' => new LengthAwarePaginator([$ended], 1, 25), 'filter' => 'inactive',
        'filterCounts' => ['' => 4, 'active' => 1, 'pending_transfer' => 1, 'action_required' => 1, 'redemption' => 1, 'inactive' => 1]],
    'show' => ['domain' => $domain, 'keys' => []],
    'setup' => ['domain' => $domain],
    'dns' => ['page'=>new DnsPage(new OwnedDomain(...[...get_object_vars($domain),'management'=>['dns'=>['url'=>'/domains/1/dns']]]),[],[],'',['A','SRV'],true,true,null,false,null),'form'=>['key'=>null,'row'=>DnsRecord::blank('A')],'keys'=>['dns'=>str_repeat('a',64)],'storeMode'=>false],
    'search' => $registration,
    'transfer' => [...$transfer, 'sld' => 'example', 'results' => [[...$checked, 'status' => 'idle']]],
    'pricing' => ['rows' => storefrontData()['endings'], 'guest' => true, 'testEnvironment' => false],
];
$recordManagement=['nameservers'=>['label'=>'Nameservers','max'=>12,'letterEnding'=>false,'current'=>['ns1.example.com','ns2.example.com'],
    'registrar'=>'Enom','url'=>'/domains/1/manage/nameservers','actions'=>['nameservers'=>'/domains/1/manage/nameservers']]];
$pendingDomain=new OwnedDomain(...[...get_object_vars($domain),'management'=>['lock'=>['label'=>'Transfer lock','progress'=>['id'=>42,'pending'=>true,'slow'=>false,'text'=>'Turning off…']]]]);
writeRenderArtifact($out.'/show-management-pending.html',view('domains::show',['domain'=>$pendingDomain,'keys'=>[]])->render());
$unknownDomain=new OwnedDomain(...[...get_object_vars($domain),'management'=>['privacy'=>['label'=>'WHOIS privacy','progress'=>['id'=>42,'pending'=>false,'unknown'=>true]]]]);
writeRenderArtifact($out.'/show-privacy-unknown.html',view('domains::show',['domain'=>$unknownDomain,'keys'=>[]])->render());
$orderDomain=new OwnedDomain(...[...get_object_vars($domain),'status'=>'Pending registration']);
writeRenderArtifact($out.'/show-order-pending.html',view('domains::show',['domain'=>$orderDomain,'keys'=>[]])->render());
$recordDomain=new OwnedDomain(...[...get_object_vars($domain),'management'=>$recordManagement]);
writeRenderArtifact($out.'/show-records.html',view('domains::show',['domain'=>$recordDomain,
    'keys'=>['nameservers'=>str_repeat('c',64)]])->render());
$ns=storefrontDom(view('domains::show',['domain'=>$recordDomain,'keys'=>['nameservers'=>str_repeat('c',64)]])->render());
$form=$ns->query('//form[@data-nameservers-max]')->item(0);$field=$ns->query('//textarea[@name="nameservers"]')->item(0);
expect($form!==null&&$field!==null,'The client fixture has the real nameserver editor');
writeRenderArtifact($out.'/nameserver-form.json',json_encode(['max'=>$form->getAttribute('data-nameservers-max'),
    'letterEnding'=>$form->getAttribute('data-nameservers-letter-ending'),'id'=>$field->getAttribute('id')],JSON_THROW_ON_ERROR));
foreach ($cases as $view => $data) {
    writeRenderArtifact($out.'/'.$view.'.html', view('domains::'.$view, $data)->render());
}
foreach ([
    'company' => ['Example Hosting (Test)', 'Fallback Cloud'],
    'app' => ['', 'Example Cloud (Local)'],
    'neutral' => ['', ''],
    'quoted' => ['Example\'s "Cloud" <script> & Co', ''],
] as $case => [$company, $appName]) {
    config(['settings.company_name' => $company, 'app.name' => $appName]);
    writeRenderArtifact($out.'/label-'.$case.'.html', view('domains::partials.client-script')->render());
}

// The DNS record form as the server answers a new type.
writeRenderArtifact($out.'/dns-types.json', json_encode(array_map(static fn ($type) => view('domains::dns', ['form' => ['key' => null, 'row' => DnsRecord::blank($type)]] + $cases['dns'])->render(),
    ['A' => 'A', 'SRV' => 'SRV']), JSON_THROW_ON_ERROR));

// Render real contact fields so the client check covers both initial suggestions and country changes.
$contacts = [];
foreach (['US', 'CA', 'GB', 'AU', ''] as $country) {
    foreach ([false, true] as $stateRequired) {
        $dom = storefrontDom(view('domains::partials.contact', ['prefix'=>'contact',
            'values'=>['country'=>$country, 'state_province'=>'Retained state'], 'stateRequired'=>$stateRequired])->render());
        $state = $dom->query('//input[@name="contact[state_province]"]')->item(0);
        $list = $dom->query('//datalist')->item(0);
        $contacts[] = ['country'=>$country, 'stateRequired'=>$stateRequired, 'state'=>$state->getAttribute('value'),
            'required'=>$state->hasAttribute('required'), 'codes'=>$list->getAttribute('data-state-codes'),
            'stateCountries'=>$dom->query('//*[@data-contact-fields]')->item(0)->getAttribute('data-state-countries'),
            'options'=>array_map(fn($option)=>$option->getAttribute('value'), iterator_to_array($dom->query('//datalist/option')))];
    }
}
writeRenderArtifact($out.'/contact-suggestions.json', json_encode($contacts, JSON_THROW_ON_ERROR));

$nativeSuccessful = true;
echo "Rendered shared client script, all including views, company-name cases and contact suggestions.\n";
