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
    ['show' => '/domains/1'], ['contacts' => false, 'required' => false], [], [], false);
$registration = storefrontData();
$registration['endings'][] = [...$registration['endings'][0], 'tld' => 'test'];
// The typed name fails once, then offers 1 to 3 years; one suggestion is available for 1 or 3, one is taken and one never answers.
$typed = [...$registration['results'][0], 'domain' => 'example.net', 'sld' => 'example', 'tld' => 'net',
    'term' => 1, 'facts' => storefrontTermFacts([1 => '12.00', 2 => '26.00', 3 => '40.00'])];
$suggested = [
    [...$typed, 'domain' => 'example.org', 'tld' => 'org', 'facts' => storefrontTermFacts([1 => '12.00', 3 => '40.00'])],
    [...$typed, 'domain' => 'example.example', 'tld' => 'example', 'status' => 'taken', 'transfer' => ['price' => '$11.00']],
    [...$typed, 'domain' => 'retry.test', 'sld' => 'retry', 'tld' => 'test'],
];
$registration['results'] = array_map(static fn (array $offer) => [...$offer, 'status' => 'idle'], [$typed, ...$suggested]);
$answers = [];
foreach ([$typed, ...$suggested] as $offer) {
    $answers[$offer['domain']] = view('domains::partials.result', ['result' => $offer])->render();
    $answers['tile:'.$offer['domain']] = ['status' => $offer['status'], 'html' => view('domains::partials.result', ['result' => $offer, 'tile' => true])->render()];
}
// Two of them once they are in the cart.
$answers['cart:example.net'] = ['status' => 'in_cart', 'html' => view('domains::partials.result', ['result' => [...$typed, 'status' => 'in_cart', 'term' => 3]])->render()];
$answers['cart:example.org'] = ['status' => 'in_cart', 'html' => view('domains::partials.result', ['result' => [...$suggested[0], 'status' => 'in_cart', 'term' => 3], 'tile' => true])->render()];
foreach (['com', 'test'] as $ending) {
    $offer = [...$typed, 'domain' => 'example.'.$ending, 'tld' => $ending];
    $answers[$offer['domain']] = view('domains::partials.result', ['result' => $offer])->render();
    $answers['tile:'.$offer['domain']] = ['status' => 'available', 'html' => view('domains::partials.result', ['result' => $offer, 'tile' => true])->render()];
}
$replace = ['name' => 'example.com', 'id' => 41, 'term' => 1, 'price' => '$10.99',
    'facts' => storefrontTermFacts([1 => '10.99'])];
$offers = [[...$typed, 'facts' => storefrontTermFacts([1 => '1.99', 2 => '12.98', 3 => '23.97'])], $suggested[0]];
writeRenderArtifact($out.'/replace.html', view('domains::search', [...$registration, 'replace' => $replace, 'results' => array_slice($registration['results'], 0, 2)])->render());
foreach ($offers as $index => $offer) {
    $answers['replace:'.$offer['domain']] = view('domains::partials.result', ['replace' => $replace, 'result' => $offer, 'tile' => $index > 0])->render();
}
// The typed name is taken: the one available suggestion is offered in its card.
$taken = [...$typed, 'status' => 'taken'];
$gone = [...$suggested[1], 'domain' => 'taken.test', 'tld' => 'test'];
writeRenderArtifact($out.'/taken.html', view('domains::search', [...$registration, 'results' => array_map(static fn (array $row) => [...$row, 'status' => 'idle'], [$taken, $suggested[0], $gone])])->render());
$answers['taken:example.net'] = ['status' => 'taken', 'html' => view('domains::partials.result', ['result' => $taken, 'asked' => true])->render()];
$answers['gone:example.net'] = ['status' => 'taken', 'html' => view('domains::partials.result', ['result' => $taken])->render()];
$answers['own:example.net'] = ['status' => 'taken', 'html' => view('domains::partials.result', ['result' => [...$taken, 'transfer' => ['price' => '$11.00']]])->render()];
$answers['gone:example.org'] = ['status' => 'taken', 'html' => view('domains::partials.result', ['result' => [...$suggested[0], 'status' => 'taken'], 'tile' => true])->render()];
$answers['taken:example.org'] = ['status' => 'available', 'offer' => true, 'html' => view('domains::partials.result', ['result' => $suggested[0], 'instead' => true])->render()];
$answers['taken:taken.test'] = ['status' => 'taken', 'html' => view('domains::partials.result', ['result' => $gone, 'tile' => true])->render()];
$transfer = storefrontData();
$checked = [...$transfer['results'][1], 'domain' => 'example.com', 'sld' => 'example', 'transferPage' => true, 'price' => '$11.00', 'cents' => 1100];
$answers['transfer-unsure:example.com'] = ['status' => 'transfer_unconfirmed', 'html' => view('domains::partials.result', ['result' => [...$checked, 'status' => 'transfer_unconfirmed']])->render()];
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
    'dns' => ['page'=>new DnsPage(new OwnedDomain(...[...get_object_vars($domain),'management'=>['dns'=>['url'=>'/domains/1/dns','asOf'=>'2026-10-18T12:00:00Z','records'=>[]]]]),[],[],'',['A','SRV'],true,true,null,false,null),'form'=>['key'=>null,'row'=>DnsRecord::blank('A')],'keys'=>['dns'=>str_repeat('a',64)],'storeMode'=>false],
    'search' => $registration,
    'transfer' => [...$transfer, 'kept' => true, 'name' => 'example.com', 'sld' => 'example', 'results' => [[...$checked, 'status' => 'idle']]],
    'pricing' => ['rows' => storefrontData()['endings'], 'guest' => true, 'testEnvironment' => false],
];
$recordManagement=['nameservers'=>['label'=>'Nameservers','max'=>12,'letterEnding'=>false,'current'=>['ns1.example.com','ns2.example.com'],
    'registrar'=>'Enom','url'=>'/domains/1/manage/nameservers','actions'=>['nameservers'=>'/domains/1/manage/nameservers']]];
$pendingDomain=new OwnedDomain(...[...get_object_vars($domain),'management'=>['lock'=>['label'=>'Transfer lock','progress'=>['id'=>42,'pending'=>true,'slow'=>false,'text'=>'Turning off…']]]]);
writeRenderArtifact($out.'/show-management-pending.html',view('domains::show',['domain'=>$pendingDomain,'keys'=>[]])->render());
foreach(['privacy'=>['label'=>'WHOIS privacy'],'forwarding'=>['label'=>'Forwarding','state'=>false,'value'=>'Off','unavailable'=>false,'redirecting'=>false]] as $setting=>$section){
    $unknownDomain=new OwnedDomain(...[...get_object_vars($domain),'management'=>[$setting=>$section+['progress'=>['id'=>42,'pending'=>false,'unknown'=>true]]]]);
    writeRenderArtifact($out."/show-$setting-unknown.html",view('domains::show',['domain'=>$unknownDomain,'keys'=>[]])->render());
}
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

// The DNS record form as the server answers a new type.
writeRenderArtifact($out.'/dns-types.json', json_encode(array_map(static fn ($type) => view('domains::dns', ['form' => ['key' => null, 'row' => DnsRecord::blank($type)]] + $cases['dns'])->render(),
    ['A' => 'A', 'SRV' => 'SRV']), JSON_THROW_ON_ERROR));

// The DNS pages that move the focus: a form opened beside a saved list and one refused, then the list right after a save.
$made = ['key' => 'made', 'row' => ['type' => 'TXT', 'name' => '', 'value' => 'v=spf1 -all'], 'action' => 'dns', 'index' => 0];
$listed = static fn (?array $form, bool $sending = false, bool $checking = false, array $item = []) => view('domains::dns', ['checking'=>$checking,
    'page' => new DnsPage($cases['dns']['page']->domain, [($item ?: $made) + ['sending' => $sending]], [$item ?: $made], $item ? 'new' : 'old', ['A', 'SRV'], true, !$sending,
    $sending ? ['id' => 7, 'plain' => 'Sending', 'sent' => true] : null, false, null, ['state' => 'saved', 'wait' => null, 'ready' => true, 'now' => ['ns1.example.net'], 'ours' => true, 'new' => ['ns2.example.net']]),
    'form' => $form, 'switch' => null] + $cases['dns'])->render();
$wrong = DnsRecord::blank('A', ['name' => 'www', 'value' => 'shop.example.net']);
$focus = ['open' => $listed(['key' => null, 'row' => DnsRecord::blank('A')]), 'refused' => $listed(['key' => null, 'row' => $wrong, 'errors' => DnsRecord::errors($wrong, 'example.com', [])])];
$focus['checking']=$listed(null,checking:true);
$focus['editing']=$listed(['key'=>'made','row'=>$made['row']],checking:true);
$focus['updated']=$listed(null,item:['key'=>'changed','row'=>['value'=>'v=spf1 mx -all']+$made['row']]+$made);
request()->query->set('sent', '7'); $focus += ['sent' => $listed(null, true)]; request()->query->remove('sent');
// What is typed, with the whole name the server draws for it. The script has to show the same one while it is typed.
$focus['names'] = array_map(static fn (array $typed) => [$typed, trim((string) storefrontDom(view('domains::dns', ['form' => ['key' => null, 'row' => DnsRecord::blank($typed['type'], $typed)]] + $cases['dns'])->render())
    ->query('//*[@data-dns-name]')->item(0)?->textContent)], [['type' => 'A', 'name' => 'WWW'], ['type' => 'A', 'name' => 'Shop.Example.com.'], ['type' => 'A', 'name' => 'www.example.net.'],
    ['type' => 'SRV', 'service' => '_sip._udp.Office', 'name' => ''], ['type' => 'SRV', 'service' => 'sip', 'name' => '@'], ['type' => 'SRV', 'service' => '', 'name' => 'office']]);
writeRenderArtifact($out.'/dns-form.json', json_encode($focus, JSON_THROW_ON_ERROR));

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
