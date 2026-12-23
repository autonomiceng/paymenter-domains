<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Renders the client domain page from synthetic DTOs, dark and light; no public I/O.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/storefront.php';
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainSummary, OwnedDomain};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaryStrings;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
storefrontViews();$out=$argv[1]??'';expect(is_dir($out),'Output directory required');
\Carbon\CarbonImmutable::setTestNow('2026-10-23 12:00:00');\Carbon\Carbon::setTestNow('2026-10-23 12:00:00');
app('view')->share('keys',array_fill_keys(['setup','recovery','code','renew','auto-renew',...OwnerActionController::ACTIONS],str_repeat('a',64)));
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
$m=[];
foreach(['nameservers'=>'Nameservers','dns'=>'DNS records','glue'=>'Glue records','ds'=>'DNSSEC','lock'=>'Transfer lock','privacy'=>'WHOIS privacy','contacts'=>'Contacts','auth_code_email'=>'Auth code']as$cap=>$label){
    $m[$cap]=['label'=>$label,'url'=>'/domains/1/manage/'.$cap,'actions'=>[$cap=>'/domains/1/manage/'.$cap]];
}
$m['nameservers']+=['registrar'=>'Example Registrar','max'=>12,'defaults'=>true,'defaultServers'=>['ns1.hosting.example','ns2.hosting.example'],'current'=>['ns1.hosting.example','ns2.hosting.example']];
$m['dns']+=['records'=>[['name'=>'@','type'=>'A','address'=>'192.0.2.1'],['name'=>'www','type'=>'CNAME','address'=>'@'],['name'=>'@','type'=>'MX','address'=>'mail.example.com']],'digest'=>str_repeat('b',64),'recordCheckHeld'=>false];
$m['glue']+=['records'=>[],'recordCheckHeld'=>false];$m['glue']['actions']=['glue_add'=>'/domains/1/manage/glue_add'];
$m['ds']+=['records'=>[],'recordCheckHeld'=>false];$m['ds']['actions']=['ds_add'=>'/domains/1/manage/ds_add'];
$m['lock']['state']=true;
$m['privacy']+=['free'=>true,'price'=>null,'state'=>true];$m['privacy']['actions']=['privacy_enable'=>'/domains/1/manage/privacy_enable','privacy_disable'=>'/domains/1/manage/privacy_disable'];
$m['contacts']+=['staged'=>false,'limits'=>ContactDetails::limits('enom'),'saved'=>[],'approved'=>null];
$m['auth_code_email']['route']='Enom emails the auth code to jane@example.com, the domain owner’s address.';$m['auth_code_email']['recipient']='jane@example.com';
$history=[['number'=>'INV-1042','status'=>'Paid','url'=>'/invoices/1042','date'=>'2027-01-04']];
$progress=[['label'=>'Nameservers','state'=>'Done','date'=>'2026-10-20'],['label'=>'Registration','state'=>'Done','date'=>'2026-03-01']];
$domain=static fn(string $name,array $more=[])=>new OwnedDomain(...[...['name'=>$name,'status'=>'Active','tone'=>'ok','expiry'=>'2027-03-01','renewal'=>'On','renewalPrice'=>'$14.99',
    'actions'=>['show'=>'/domains/1','billing'=>'/services/1','autoPay'=>'/account/payment-methods'],'progress'=>$progress,'setup'=>[],'transfer'=>[],'management'=>$m,'testEnvironment'=>false,'history'=>$history,'owner'=>['name'=>'Jane Doe','email'=>'jane@example.com'],
    'renewNow'=>['url'=>'/domains/1/renew','terms'=>[1,2,3],'order_by'=>'2027-02-28'],'autoRenew'=>['url'=>'/domains/1/auto-renew','enabled'=>true]],...$more]);
$summary=static fn(OwnedDomain $d,array $more=[])=>new DomainSummary($d->name,null,'managed','domain.registration.platform',[],DomainSummaryStrings::all(),...[
    'expiry'=>$d->expiry,'expiryPrecision'=>'date','expirySource'=>null,'renewalDueAt'=>'2027-02-01','renewalPrice'=>$d->renewalPrice,
    'urls'=>['detail'=>'/domains/1','support'=>'/tickets/create'],...$more]);
$paused=$m;$paused['dns']['records']=null;$paused['ds']['records']=null;
$cases=[
    'active'=>[$domain('example.com'),['daysLeft'=>129]],
    'auto-renew-off'=>[$domain('renewal-off.example',['renewal'=>'Off','renewalOff'=>'owner','autoRenew'=>['url'=>'/domains/1/auto-renew','enabled'=>false],'expiry'=>'2027-01-20']),['daysLeft'=>89,'renewalOff'=>true,'renewalDueAt'=>null]],
    'demo-sync-paused'=>[$domain('demo-paused.example',['demo'=>true,'syncPaused'=>true,'management'=>$paused]),['daysLeft'=>129,'demo'=>true]],
    'test-mode'=>[$domain('test-expiring.example',['testEnvironment'=>true,'expiry'=>'2026-11-02']),['daysLeft'=>10,'testEnvironment'=>true,'renewalDueAt'=>null,'renewalInvoiceMissing'=>true,'renewalIssueAt'=>'2026-10-03']],
    'missing-expiry'=>[$domain('missing-expiry.example',['expiry'=>null,'renewNow'=>[],'owner'=>null]),['renewalDueAt'=>null]],
    'pending'=>[$domain('pending-transfer.example',['status'=>'Pending transfer','tone'=>'prog','renewal'=>'','expiry'=>null,'management'=>[],'renewNow'=>[],'autoRenew'=>[],'progress'=>[['label'=>'Transfer','state'=>'In progress']],'history'=>[],
        'actions'=>['show'=>'/domains/1','code'=>'/domains/1/transfer-code'],'transfer'=>['open'=>true,'received'=>false,'phase'=>'editing']]),['expiryWaits'=>'transfer','renewalDueAt'=>null]],
];
$cases['invoice-due']=[$domain('invoice-due.example',['expiry'=>'2028-10-25','renewalDue'=>'2028-10-18','renewNow'=>['invoice'=>'/invoices/1043'],'invoiceLink'=>['name'=>'INV-1043','url'=>'/invoices/1043','paid'=>false,'status'=>'pending','action'=>'pay']]),['daysLeft'=>733]];
$cases['saved-auth-code']=[new OwnedDomain(...[...get_object_vars($cases['pending'][0]),'name'=>'saved-code.example','transfer'=>['open'=>true,'received'=>true,'phase'=>'editing']]),$cases['pending'][1]];
// Each state of the page as drawn: where DNS lives, glue, a failed read, redemption and the renewal invoice.
$family=static fn(string $kind,array $more=[])=>['kind'=>$kind,'label'=>$kind,'state'=>'complete','value'=>'Complete','count'=>0,'counted'=>'0 records','at'=>'2026-10-22T12:00:00Z','last_good_at'=>null,'confirmed'=>null,'customer'=>'','staff'=>'',...$more];
$dns=static fn(array $row)=>[...array_diff_key($m,['dns'=>1,'ds'=>1,'privacy'=>1]),'dns'=>['label'=>'DNS records','url'=>null,'actions'=>[],'family_only'=>true,'family'=>$family('dns',['state'=>'unsupported',...$row])],'ds'=>$m['ds']];
$sheet=static fn(array $management,array $more=[])=>$domain('example.com',['management'=>$management,'progress'=>[],'history'=>[],'expiry'=>'2027-12-21','autoPay'=>true,'autoPayMethod'=>'Visa **** 4242',...$more]);
$ours=$dns(['host'=>'ours','customer'=>'To change DNS records, open a ticket.']);$at=['daysLeft'=>424,'renewalIssueAt'=>'2027-11-21'];
$registrar=$m;$registrar['dns']['family']=$family('dns',['host'=>'registrar','count'=>5]);$registrar['srv']=['label'=>'SRV records','url'=>null,'actions'=>[],'records'=>[['service'=>'sip','protocol'=>'tcp','priority'=>1,'weight'=>1,'port'=>5060,'target'=>'sip.example.com']]];
$glue=$ours;$glue['glue']['records']=[['host'=>'ns1.example.com','ip'=>'203.0.113.10']];$glue['glue']['actions']=array_map(static fn($a)=>'/domains/1/manage/'.$a,['glue_add'=>'glue_add','glue_update'=>'glue_update','glue_delete'=>'glue_delete']);
$two=$glue;$two['glue']['records'][]=['host'=>'ns2.example.com','ip'=>'203.0.113.11'];
$quiet=array_map(static fn($section)=>[...$section,'actions'=>[]],$ours);
$unpaid=['renewNow'=>['invoice'=>'/invoices/198'],'invoiceLink'=>['name'=>'INV-198','url'=>'/invoices/198','paid'=>false,'status'=>'pending','action'=>'pay']];
$redeemed=['status'=>'Redemption','tone'=>'err','expiry'=>'2026-09-14','daysLeft'=>-39,'redemption'=>true,'restoreFee'=>'$189.98','renewNow'=>[],'autoRenew'=>[],'management'=>$quiet];
$cases+=[
    'sheet-hosting'=>[$sheet($dns(['host'=>'hosting','hosting'=>1,'customer'=>'In your hosting control panel'])),$at],
    'sheet-no-hosting'=>[$sheet($ours),$at],
    'sheet-registrar'=>[$sheet($registrar),$at],
    'sheet-elsewhere'=>[$sheet($dns(['host'=>'other','customer'=>'Ask your DNS host for these records.'])),$at],
    'sheet-nameservers-form'=>[$sheet($ours),$at,'nameservers'],
    'sheet-glue-add'=>[$sheet($ours),$at,'glue-add'],
    'sheet-glue'=>[$sheet($glue),$at],
    'sheet-glue-edit'=>[$sheet($glue),$at,'glue'],
    'sheet-glue-two'=>[$sheet($two),$at,'glue'],
    'sheet-failed-read'=>[$sheet($ours,['recordNotice'=>'We couldn’t refresh this domain’s details. Last updated Oct 20, 2026.']),$at],
    'sheet-redemption'=>[$sheet([],$redeemed),['daysLeft'=>-39]],
    'sheet-redemption-processing'=>[$sheet([],[...$redeemed,...$unpaid,'invoiceLink'=>['status'=>'processing','action'=>null]+$unpaid['invoiceLink']]),['daysLeft'=>-39]],
    'sheet-past-due'=>[$sheet($ours,['expiry'=>'2026-11-05','autoPay'=>false,'renewalDue'=>'2026-10-20','renewalPastDue'=>true,...$unpaid]),['daysLeft'=>13]],
    'sheet-paid'=>[$sheet($ours,['renewNow'=>['status'=>'paid'],'invoiceLink'=>['paid'=>true,'status'=>'paid','action'=>'open']+$unpaid['invoiceLink']]),['daysLeft'=>13]],
    'sheet-returned'=>[$sheet($ours,['renewNow'=>['status'=>'returned','note'=>'We added $10.99 to account credit.'],'invoiceLink'=>['paid'=>true,'status'=>'returned','action'=>'open']+$unpaid['invoiceLink']]),['daysLeft'=>13]],
];
// Paymenter default theme colours (themes/default/views/layouts/colors.blade.php), so both modes read as they do in the client area.
$colors=':root{--color-primary:229 100% 64%;--color-neutral:220 25% 85%;--color-base:0 0% 0%;--color-muted:0 0% 40%;--color-success:142 71% 45%;--color-error:0 75% 60%;--color-warning:25 95% 53%;--color-info:210 100% 60%;--color-background:100 100% 100%;--color-background-secondary:0 0% 97%}'
    .'.dark{--color-neutral:0 0% 17%;--color-base:100 100% 100%;--color-muted:220 0% 53%;--color-background:240 18% 9%;--color-background-secondary:240 13% 11%}';
foreach($cases as $case=>$shown){
    [$d,$more]=$shown;request()->query->set('edit',$shown[2]??null);
    $html=view('domains::show',['domain'=>$d,'summary'=>$summary($d,$more)])->render();
    if ($case === 'invoice-due') {
        $headings = storefrontDom($html)->query('//h1');
        same(1, $headings->length, 'The invoice-due domain has one main heading');
        expect(str_contains($headings->item(0)->textContent, $d->name), 'The heading names its domain');
    }
    // Only the auth code row may name the registrar.
    $dom=storefrontDom($html);
    foreach(iterator_to_array($dom->query('//*[@id="auth_code_email"]|//style|//script'))as$node){$node->parentNode->removeChild($node);}
    foreach(['enom','namesilo']as$registrar){expect(!str_contains(strtolower($dom->document->textContent),$registrar),'No registrar names outside the auth code row: '.$case);}
    expect(!str_contains($html,'—'),'No em dashes: '.$case);
    foreach(['dark','light']as$mode){
        $doc=str_replace(['<html>','<head>','</head>'],['<html lang="en" class="'.$mode.'">','<head><meta charset="utf-8">','<style>'.$colors.'*{box-sizing:border-box}h1,h2,h3,p,dl,dd,ul,ol{margin:0;padding:0}ul,ol{list-style:none}body{margin:0;padding:32px;background:hsl(var(--color-background));font:15px/1.5 system-ui}</style></head>'],$html);
        writeRenderArtifact($out.'/domain-page-'.$case.'-'.$mode.'.html',$doc);
    }
}
$nativeSuccessful=true;echo "Client domain page rendered dark and light.\n";
