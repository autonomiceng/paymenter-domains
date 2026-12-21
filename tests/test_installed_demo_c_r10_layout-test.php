<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Presentation\State;
storefrontViews();
$families=['next_read'=>null,'read_stopped'=>false,'read_code'=>null,'stale'=>false,'at'=>null,'failed_family'=>null,'last_complete_at'=>null,'caa'=>[], 'rows'=>[
    ['label'=>'DNS records','kind'=>'dns','state'=>'unknown','value'=>'Unknown','staff'=>'No current complete read. Sync this domain.','customer'=>'We’re checking these records.','at'=>null,'last_good_at'=>null],
    ['label'=>'Contacts','kind'=>'contacts','state'=>'partial','value'=>'Partial','staff'=>'Registrant returned; some contacts did not. Refresh contacts before editing.','customer'=>'We’re checking the rest.','at'=>null,'last_good_at'=>null],
    ['label'=>'Nameservers','kind'=>'nameservers','state'=>'complete','counted'=>'2 nameservers','staff'=>'2 nameservers checked.','customer'=>'2 nameservers checked.','at'=>null,'last_good_at'=>null],
    ['label'=>'Glue records','kind'=>'glue','state'=>'unsupported','value'=>'Unsupported','staff'=>'No supported read contract.','customer'=>'These records cannot be read here.','at'=>null,'last_good_at'=>null]]];
$staff=view('domains::management.record-families',['recordFamilies'=>$families,'staff'=>true])->render();
$section=['inventory'=>[['name'=>'@','type'=>'A','address'=>'192.0.2.10','ttl'=>3600],['name'=>'www','type'=>'CNAME','address'=>'hosting.example.com','ttl'=>300]],'caa'=>[['name'=>'@','value'=>'0 issue "ca.example"','ttl'=>3600]],'actions'=>[]];
$customer=view('domains::management.dns-inventory',compact('section'))->render();
$failures=[];
$check=static function(bool $ok,string $message)use(&$failures):void{if(!$ok){$failures[]=$message;}};
$dom=storefrontDom($customer);
$values=array_map(static fn($cell)=>trim($cell->textContent),iterator_to_array($dom->query('//tbody/tr/td[3]')));
$check($values===['192.0.2.10','hosting.example.com','0 issue "ca.example"'],'DNS inventory retains ordinary and CAA values');
$check($dom->query('//tbody/tr[@data-read-only]')->length===3,'Records without edit actions retain their read-only state');
$check($dom->query('//tbody/tr//input | //tbody/tr//button | //tbody/tr//a[@href] | //tbody/tr//select | //tbody/tr//textarea')->length===0,'Records without edit actions expose no edit controls');
$dom=storefrontDom($staff);
foreach(['contacts'=>State::NeedsReview->label(),'nameservers'=>$families['rows'][2]['counted'],'glue'=>State::NotSupported->label(),'dns'=>State::NotReadYet->label()] as $kind=>$value){
    $check(str_contains($dom->query('//*[@data-record-family="'.$kind.'"]')->item(0)?->textContent??'',$value),'Staff record family reports '.$kind.' as '.$value);
}
// An unread family and a failed read need different next steps, even without a skin.
$families['rows'][0]['read_failed']=true;
$failed=storefrontDom(view('domains::management.record-families',['recordFamilies'=>$families,'staff'=>true])->render());
$check(str_contains($failed->query('//*[@data-record-family="dns"]')->item(0)?->textContent??'',State::CouldntRead->label()),'Failed DNS is distinct from a first read');
expect($failures===[],implode('; ',$failures));
$nativeSuccessful=true;echo "Demo C R10 native layouts passed.\n";
