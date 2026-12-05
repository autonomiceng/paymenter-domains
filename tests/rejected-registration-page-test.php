<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A registration or transfer the registrar rejected: the customer page promises no expiry.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/storefront.php';
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, Missing, OwnedDomain};

storefrontViews();
// Tags become spaces: a heading, a label and a value piece sit next to each other with no whitespace between them.
$norm=static fn(string $html)=>trim(preg_replace('/\s+/',' ',html_entity_decode(strip_tags(preg_replace('/<[^>]+>/',' $0 ',$html)),ENT_QUOTES|ENT_HTML5)));
$owned=static fn(string $reason,string $renewal)=>new OwnedDomain(...['rejected.example','Failed','bad',null,$renewal,null,['show'=>'/domains/1'],[],[],[],[],false,'statusReason'=>$reason]);
foreach(['Registration did not finish'=>['Not registered',''],'Transfer did not finish'=>['Not transferred','The domain stays at your current registrar. ']] as $reason=>[$value,$note]){
    $note=trim($note);
    same(['missing'=>false,'tone'=>null,'value'=>$value,'note'=>$note],DomainPage::expires($owned($reason,''),null,'/tickets/create'),$reason.': Expires says what happened');
    $card=$norm(view('domains::partials.owner-renew',['domain'=>$owned($reason,''),'support'=>'/tickets/create'])->render());
    $want=trim($value.' '.$note).(Missing::supportUrl()!==null?' Contact support':'');
    expect(str_starts_with($card,'Renewal Expires '.$want)&&!str_contains($card,Missing::FILLS)&&!str_contains($card,Missing::LABEL),$reason.': the Renewal card reads '.$want.', got '.$card);
    same(null,DomainPage::nextInvoice($owned($reason,'On'),null,'/tickets/create'),$reason.': no next invoice is promised');
}
// A domain still waiting for its first expiry keeps the existing Missing line.
same(true,DomainPage::expires(new OwnedDomain('waiting.example','Active','ok',null,'',null,['show'=>'/domains/1'],[],[],[],[],false),null,'/tickets/create')['missing'],'Other missing expiries are unchanged');


$nativeSuccessful=true;echo "Rejected registration page checked.\n";
