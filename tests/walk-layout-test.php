<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Real Blade layout fixtures and browser assertions.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/storefront.php';
require dirname(__DIR__).'/Domains/routes/web.php';
use Paymenter\Extensions\Servers\Domains\Presentation\OwnedDomain;
storefrontViews();
$data=storefrontData();
$data['endings'][0]['transfer']=null;
$pages=[];
foreach(['annual'=>[1],'terms'=>[1,3]] as $case=>$terms){
    $rows=[$data['endings'][0]];$rows[0]['terms']=$terms;
    $pages['pricing-'.$case]=view('domains::pricing',['rows'=>$rows,'guest'=>true,'testEnvironment'=>false])->render();
    $dom=storefrontDom($pages['pricing-'.$case]);
    same(1,$dom->query('//td[@data-label="Transfer"]//*[@data-not-for-sale]')->length,'Missing transfer offer remains explicit');
}
$entry=['tone'=>'ok','lines'=>[],'who'=>'You','found'=>false,'request'=>null,'invoice'=>null];
$domain=new OwnedDomain('example.com','Active','ok','2027-03-01','On','$14.00',[],[],[],[],false,
    history:[['kind'=>'renew','title'=>'Domain renewed','at'=>new DateTimeImmutable('2026-10-21'),'lines'=>['1 year, until Mar 1, 2027'],'invoice'=>['INV-1042','/invoices/1042']]+$entry,['kind'=>'nameservers','title'=>'Nameservers changed','at'=>new DateTimeImmutable('2026-10-20')]+$entry]);
$pages['history']='<html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body><div class="domains">'.view('domains::partials.styles')->render().view('domains::partials.activity',['domain'=>$domain])->render().'</div></body></html>';
// History is a trace, as in the approved customer domain mock: one step per row, newest first.
$steps=domainPage($pages['history'])['history'];
same([['renew',['2026-10-21T00:00:00+00:00'],['/invoices/1042']],['nameservers',['2026-10-20T00:00:00+00:00'],[]]],array_map(fn($step)=>[$step['state'],$step['dates'],$step['links']],$steps),'Each entry has its date and its invoice');
if(isset($argv[1])){
    expect(is_dir($argv[1]),'Existing output directory required');
    $css='*{box-sizing:border-box}body{margin:0;padding:24px;background:#14141b;color:#eee;font:15px/1.5 system-ui}h1,h2,p{margin:0}.domains{--color-base:0 0% 95%;--color-muted:0 0% 60%;--color-neutral:0 0% 22%;--color-background:240 18% 9%;--color-background-secondary:240 13% 11%;--color-primary:229 100% 64%}';
    foreach($pages as $name=>$html){
        $html=preg_replace('#<script\b[^>]*>.*?</script>#s','',$html);
        $html=str_replace('</head>','<meta charset="utf-8"><style>'.$css.'</style></head>',$html);
        writeRenderArtifact($argv[1].'/'.$name.'.html',$html);
    }
}
$nativeSuccessful=true;echo "Walk layout Blade fixtures passed.\n";
