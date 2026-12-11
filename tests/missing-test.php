<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A value the page expects but does not have reads "Missing" with its cause and one fix.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/storefront.php';
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Presentation\Missing;
storefrontViews();

same('Missing',Missing::LABEL,'One word everywhere');
foreach ([null,'',[]] as $value) { expect(Missing::is($value),'Blank values are missing: '.json_encode($value)); }
foreach (['Off','No glue records',false,0,'0'] as $value) { expect(!Missing::is($value),'Values that say something are not missing: '.json_encode($value)); }

// Client partial: danger text with a decorative icon, then the cause, then the one fix.
$text=static fn(DOMXPath $dom,string $query)=>array_map(fn($n)=>trim($n->textContent),iterator_to_array($dom->query($query)));
$full=storefrontDom(view('domains::partials.missing',['cause'=>'Shows when the transfer completes','fix'=>['label'=>'Renew now','url'=>'/domains/1/renew']])->render());
same(['Missing'],$text($full,'//*[@class="domains-missing"]'),'The value reads Missing');
same('Missing Shows when the transfer completes Renew now',trim(preg_replace('/\s+/',' ',$full->query('//body')->item(0)->textContent)),'Value, cause and fix read as separate words');
same('true',$full->query('//*[@class="domains-missing"]/svg')->item(0)?->getAttribute('aria-hidden'),'The warning icon is decorative');
same(['Shows when the transfer completes'],$text($full,'//*[@class="domains-missing__cause"]'),'The cause sits next to the value');
same(['Renew now'],$text($full,'//a[contains(@class,"domains-missing__fix")]'),'One fix next to it');
same('/domains/1/renew',$full->query('//a[contains(@class,"domains-missing__fix")]')->item(0)?->getAttribute('href'),'The fix links to its action');
$bare=storefrontDom(view('domains::partials.missing')->render());
same(['Missing'],$text($bare,'//body/*'),'Without a cause or fix only the value shows (the page notice holds them)');
$slot=view('domains::partials.missing',['fix'=>new HtmlString('<button type="submit" class="domains-btn">Check status</button>')])->render();
same(['Check status'],$text(storefrontDom($slot),'//button'),'The fix slot takes a button or form');
same(view('domains::partials.missing',['cause'=>'No lifecycle policy saved'])->render(),Missing::html('No lifecycle policy saved')->toHtml(),'Missing::html renders the partial');
expect(!preg_match('/unknown|not recorded|unavailable/i',strip_tags(Missing::html('x')->toHtml())),'No other word for a missing value');

$nativeSuccessful=true;echo "Missing value checks passed.\n";
