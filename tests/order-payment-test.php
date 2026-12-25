<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. A pending order says where its payment stands, the same on the list and the page, and History says why a change failed.
declare(strict_types=1);
$fixtureRegistrars=['namesilo','enom'];
require __DIR__.'/Support/operation-fixture.php';require __DIR__.'/Support/storefront.php';
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
use App\Models\Invoice;
use Illuminate\Support\Carbon;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainListRow, DomainPage, DomainSummary, OwnedDomain, StatusPill};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainSummaryStrings, OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;

require __DIR__.'/Support/owner-pages.php';
$norm=static fn(string $html)=>preg_replace('/\s+/',' ',trim(html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5)));
$d=static fn(array $more=[])=>(new Domain)->forceFill(['status'=>'registration_pending','registrar_key'=>'enom',...$more]);
$op=static fn(array $more=[])=>(new Operation)->forceFill(['action'=>'register','state'=>'queued','safe_code'=>null,'policy'=>[],'payload'=>[],...$more]);
$invoice=static function(string $status){$i=(new Invoice)->forceFill(['id'=>11,'status'=>$status]);$i->exists=true;return $i;};

// Which order state each case reaches.
$waiting=$op(['state'=>'waiting']);
$unpaid=OwnedDomains::order($d(),$waiting,$invoice('pending'));
same('unpaid',$unpaid['state'],'An open invoice leaves the order unpaid');
same(route('invoices.show',11),$unpaid['invoice'],'Unpaid order links straight to its invoice');
same('paid',OwnedDomains::order($d(),$op(),$invoice('paid'))['state'],'Paid and queued');
same('paid',OwnedDomains::order($d(),$op(['state'=>'held','safe_code'=>'processing']),$invoice('paid'))['state'],'Paid and held by us');
same('paid',OwnedDomains::order($d(),$op(['state'=>'waiting']),$invoice('paid'))['state'],'Paid but not picked up yet');
same('transfer',OwnedDomains::order($d(['status'=>'transfer_pending']),$op(['action'=>'transfer','payload'=>['epp'=>'Good-Code-123']]),$invoice('paid'))['kind'],'A transfer says transfer');
same('cancelled',OwnedDomains::order($d(),$op(['state'=>'waiting']),$invoice('cancelled'))['state'],'A cancelled invoice cannot be paid');
same('cancelled',OwnedDomains::order($d(),$op(['state'=>'waiting']),$invoice('pending'),true)['state'],'A cancelled service offers no payment');
same('cancelled',OwnedDomains::order($d(),$op(),$invoice('paid'),true)['state'],'A cancelled service is never being finished');
// A worker's live claim and its sealed send are still being finished, even once the service closes.
$sending=$new('payment-sending-placeholder.com');$finishing=[];
$finished=static function()use($sending,$clock,&$finishing):void{$fresh=$sending->fresh();$facts=$fresh->acquisitionAttemptFacts();
    $finishing[]=[$facts?->claiming($clock->now()),$facts?->sealed(),OwnedDomains::order($fresh->domain,$fresh,Invoice::find($fresh->invoice_id),true)['state']??null];};
$preflight->during=$finished;$writer->during=$finished;
try{$engine->execute($sending->id);}finally{$preflight->during=null;$writer->during=null;}
same([[true,false,'paid'],[false,true,'paid']],$finishing,'A picked up and a sent order are still being finished');
// A failed request reads Failed to customer and staff; a credited one reads Cancelled; an unpaid close is not a failure.
$rejected=fn(string $code,string $action='transfer',array $money=[])=>OwnedDomains::order($d(['status'=>$action==='transfer'?'transfer_pending':'registration_pending']),$op(['action'=>$action,'state'=>'rejected','safe_code'=>$code,...$money]),$invoice('paid'));
$pill=fn(array $order)=>StatusPill::of(...OwnedDomains::orderStatus(['transfer_pending',null],$d(['status'=>'transfer_pending']),$order));
same(['Failed','Transfer did not finish'],[$pill($rejected('transfer_provider_rejected'))['label'],$pill($rejected('transfer_provider_rejected'))['reason']],'Failed transfer says so');
// A stored rejected order whose $12.00 account credit return is a native row on its paid invoice.
$credited=static function(string $name,string $action,string $code,string $status)use($new):array{
    $o=$new($name,false);Illuminate\Support\Facades\DB::table('invoices')->where('id',$o->invoice_id)->update(['status'=>'paid']);
    $paid=Illuminate\Support\Facades\DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$o->invoice_id,'amount'=>'12.00','fee'=>'0.00','status'=>'succeeded','created_at'=>now(),'updated_at'=>now()]);
    $o->forceFill(['action'=>$action,'state'=>'rejected','safe_code'=>$code])->saveQuietly();$o->domain->forceFill(['status'=>$status])->saveQuietly();
    MoneyFacts::retain($o,MoneyFacts::credit(MoneyFacts::creditOf($o),[$paid=>1200]));
    return OwnedDomains::order($o->domain->fresh(),$o->fresh(),Invoice::find($o->invoice_id));
};
same(['Cancelled',null],[$pill($order=$credited('payment-credit-transfer-placeholder.com','transfer','refund_approved','transfer_pending'))['label'],$pill($order)['reason']],'Credited order reads Cancelled');
same(['Cancelled',null],[$pill($order=$credited('payment-credit-register-placeholder.com','register','refund_approved','registration_rejected'))['label'],$pill($order)['reason']],'Applying the credit keeps the order Cancelled');
same([],OwnedDomains::order($d(['status'=>'registration_rejected']),$op(['state'=>'rejected','safe_code'=>'preflight_failed']),$invoice('paid')),'A failed domain stays Failed');
same([],$rejected('acquisition_cancelled_unpaid'),'Unpaid close is not a failed order');
// A completed gateway return cancels the order without calling it account credit.
$returnGateway=App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic return','type'=>'gateway','enabled'=>true]);
foreach(['refunded','credited','pending','reserved','review'] as $result){
    $financial=$new('payment-display-'.$result.'-placeholder.com',false);
    Illuminate\Support\Facades\DB::table('invoices')->where('id',$financial->invoice_id)->update(['status'=>'paid']);
    $payment=App\Models\InvoiceTransaction::findOrFail(Illuminate\Support\Facades\DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$financial->invoice_id,'amount'=>$financial->amount,'fee'=>'0.00','status'=>'succeeded','gateway_id'=>$returnGateway->id,'transaction_id'=>'synthetic_display_'.$result,'created_at'=>now(),'updated_at'=>now()]));
    $minor=\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($financial->amount);
    $financial->forceFill(['state'=>'rejected','safe_code'=>'refund_approved'])->saveQuietly();
    MoneyFacts::retainQuietly($financial,'original_payment');$key='domains:operation:'.$financial->id.':refund:receipt:'.hash('sha256','synthetic_display_'.$result);
    MoneyReceiptGateway::$returns[$key]=['state'=>$result,'key'=>'synthetic_reversal_'.$result,'amount_minor'=>$minor,'refund_id'=>null,'receipt'=>'synthetic_display_'.$result,'invoice_id'=>(int)$financial->invoice_id];
    if($result==='refunded'){MoneyReceiptGateway::complete(Invoice::find($financial->invoice_id),$key);}
    if($result==='credited'){MoneyReceiptGateway::$returns[$key]['state']='pending';MoneyReceiptGateway::credit(Invoice::find($financial->invoice_id),$key);}
    $returned=OwnedDomains::order($financial->domain,$financial,Invoice::find($financial->invoice_id));
    same(in_array($result,['refunded','credited'],true)?'Cancelled':'Under review',$pill($returned)['label'],'Gateway return pill agrees with '.$result);
    same(['pending'=>$minor,'reserved'=>$minor][$result]??0,$returned['money'][3],'What is still on its way: '.$result);
}
// Paid stays true while the owner still has a step, and the status names the step, never the invoice.
$next=static fn(array $order)=>[$order['state']??null,$order['next']??null];
same(['paid','setup_required'],$next(OwnedDomains::order($d(),$op(['state'=>'held','safe_code'=>'contact_details_required']),$invoice('paid'))),'A hold only the owner can clear never says nothing to do');
$noCode=OwnedDomains::order($d(['status'=>'transfer_pending']),$op(['action'=>'transfer','state'=>'waiting']),$invoice('paid'));
same(['paid','awaiting_code'],$next($noCode),'A paid transfer still needs its auth code');
same('Auth code needed',StatusPill::of(...OwnedDomains::orderStatus(['awaiting_payment',null],$d(['status'=>'transfer_pending']),$noCode))['reason'],'Paid transfer never says Invoice not paid');
$ownerSetup=$new('paid-setup-placeholder.com',paid:false);$ownerSetup->payload=['nameservers'=>[]]+$ownerSetup->payload;
$setupDomain=$ownerSetup->domain;
$noSetup=OwnedDomains::order($setupDomain,$ownerSetup,$invoice('paid'));
same(['paid','setup_required'],$next($noSetup),'Paid, and setup is still the owner\'s');
same('Finish setup',StatusPill::of(...OwnedDomains::orderStatus(['awaiting_payment',null],$d(),$noSetup))['reason'],'Paid setup never says Invoice not paid');
same(['registration_pending',null],OwnedDomains::orderStatus(['awaiting_payment',null],$d(),['state'=>'paid','next'=>null]),'Paid with nothing left is pending');
$unpaidStatus=OwnedDomains::orderStatus(['awaiting_payment',null],$d(),$unpaid);
same(['awaiting_payment',null],$unpaidStatus,'Unpaid stays unpaid');
same([],OwnedDomains::order($d(['status'=>'active']),$op(),$invoice('paid')),'Only pending orders');
same([],OwnedDomains::order($d(),null,null),'No order, no line');

// Use the storefront layout after the commerce fixture has loaded the native theme.
storefrontViews();app('view')->getFinder()->flush();
// One word and one treatment on the list and the page.
$summary=static fn(array $order)=>new DomainSummary('order.example',null,'managed','domain.registration.unknown',[],DomainSummaryStrings::all(),...[
    'expiry'=>null,'expiryPrecision'=>null,'expirySource'=>null,'renewalPrice'=>null,'urls'=>['detail'=>'/domains/1','support'=>'/tickets/create'],'order'=>$order,'expiryWaits'=>'registration']);
$owned=static fn(array $order)=>new OwnedDomain('order.example','Pending registration','warn',null,'',null,['show'=>'/domains/1'],[],[],[],[],false,order:$order);
$paid=['state'=>'paid','kind'=>'registration'];
$detail=static function(Operation $op)use($owners):array{
    storefrontViews();app('view')->getFinder()->flush();
    $domain=$owners->present($op->domain->fresh());
    return domainPage(view('domains::show',['domain'=>$domain,'keys'=>['cancel-order'=>'key']])->render());
};
foreach ([$new('payment-processing-placeholder.com',false),$new('payment-transfer-placeholder.com',false,action:'transfer')] as $purchase) {
    $payment=App\Models\InvoiceTransaction::withoutEvents(fn()=>App\Models\InvoiceTransaction::create(['invoice_id'=>$purchase->invoice_id,'amount'=>$purchase->amount,'fee'=>'0.00','status'=>'processing']));
    $processing=$detail($purchase);
    same(['processing','processing',[]],[$processing['status']['state'],$processing['invoice']['state']??null,array_intersect(['pay','cancel_order','due'],array_keys($processing))],'Payment in progress leaves no further payment or cancellation step');
    $payment->forceFill(['status'=>'failed'])->saveQuietly();
    $bill=Invoice::findOrFail($purchase->invoice_id);$page=$detail($purchase);
    same(['unpaid','pending',[route('invoices.show',$bill)],[$bill->due_at->format('Y-m-d')]],[$page['status']['state'],$page['invoice']['state'],$page['invoice']['links'],$page['due']['dates']],'The unpaid order names its own invoice and deadline');
    same([true,[route('invoices.show',['invoice'=>$bill,'pay'=>1])],[]],[isset($page['cancel_order']),$page['pay']['links'],array_intersect(['expires','auto_renew','notice'],array_keys($page))],'Only order actions appear before payment');
    expect(str_contains($page['pay']['text'],Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge((string)$bill->remaining)),'Pay carries the invoice balance');
    $row=new DomainSummary(...[...get_object_vars($summary($owners->present($purchase->domain)->order)),'statusState'=>$unpaidStatus[0]]);
    $list=storefrontDom(view('domains::index',['domains'=>new Illuminate\Pagination\LengthAwarePaginator([$row],1,25)])->render());
    same(1,$list->query('//a[@href="'.route('invoices.show',$bill).'"]')->length,'One invoice action on the list');
    same(null,DomainListRow::cells($row)['expires'],'No expiry read error before payment');
    // Render both terminal and held order projections through the same page as the payable order.
    $bill->forceFill(['status'=>'cancelled'])->saveQuietly();
    $ended=$detail($purchase);
    same(['cancelled',[]],[$ended['status']['state'],array_intersect(['pay','cancel_order','due'],array_keys($ended))],'No order actions after cancellation');
    $bill->forceFill(['status'=>'paid'])->saveQuietly();
    $purchase->forceFill(['state'=>'held','safe_code'=>'processing'])->saveQuietly();
    $held=$detail($purchase);
    same(['under_review',true,[]],[$held['status']['state'],isset($held['notice']),array_intersect(['pay','cancel_order','due'],array_keys($held))],'A held order shows the check without requesting payment');
}
$renewalBill=$invoice('pending');$url=route('invoices.show',$renewalBill);
$renewal=new OwnedDomain('renew.example','Active','ok','2027-10-20','On',null,['show'=>'/domains/1'],[],[],[],[],false,
    invoiceLink:['name'=>'INV-11','url'=>$url,'status'=>'pending','action'=>'pay'],renewNow:['invoice'=>$url],
    history:[['number'=>'INV-11','status'=>'Unpaid','url'=>$url,'date'=>'2027-09-25']]);
$page=domainPage(view('domains::show',['domain'=>$renewal])->render());
same([[route('invoices.show',['invoice'=>$renewalBill,'pay'=>1])],[$url],[$url]],[$page['pay']['links'],$page['invoice']['links'],$page['history'][0]['links']],'Only Pay opens the payment dialog for a renewal');
$list=DomainListRow::expires($summary($paid));
same($list,DomainPage::expires($owned($paid),$summary($paid),'/tickets/create'),'List and page share Expires');
same($list,DomainPage::expires($owned($paid),null,'/tickets/create'),'The page says the same with no summary');
same([DomainListRow::AFTER['registration'],false,null],[$list['value'],$list['support'],$list['note']],'A pending registration says when the date shows and asks for nothing');

// The page notice.
$required=DomainListRow::orderExpires(['state'=>'paid','kind'=>'registration','next'=>'setup_required']);
same([true,null],[isset($required['cause']),$required['fix']],'Expires names the owner\'s step');
same(DomainListRow::after('transfer'),DomainListRow::orderExpires(['state'=>'paid','kind'=>'transfer','next'=>'awaiting_code']),'Expires stays calm while the notice asks for the code');
// slop-sweep: a complimentary order says so, as its page notice does.
same([true,DomainListRow::AFTER['transfer']],[DomainListRow::orderExpires(['state'=>'paid','kind'=>'registration','next'=>'setup_required','complimentary'=>true])['funding'],DomainListRow::orderExpires(['state'=>'paid','kind'=>'transfer','next'=>'awaiting_code','complimentary'=>true])['value']],'Complimentary Expires names no payment');
same(null,DomainPage::notice($owned(['state'=>'paid','kind'=>'registration','next'=>'setup_required']),'/tickets/create'),'Never says nothing to do while a step is left');
// A paid NameSilo registration with default nameservers goes ahead by itself: choosing nameservers is optional, never Action required.
$ownerSetup->state='queued';
$needed=OwnedDomains::order($setupDomain,$ownerSetup,$invoice('paid'));
$ownerSetup->payload=[...$ownerSetup->payload,'nameservers'=>['ns1.provider.example','ns2.provider.example']];
$optional=OwnedDomains::order($setupDomain,$ownerSetup,$invoice('paid'));
same(['paid','setup_optional'],[$optional['state'],$optional['next']],'Default nameservers make setup optional');
same('registration_pending',OwnedDomains::orderStatus(['awaiting_payment',null],$d(['registrar_key'=>'namesilo']),$optional)[0],'Optional setup keeps Pending registration');
expect(DomainListRow::orderExpires($optional)['cause']!==$required['cause'],'Optional and required setup have different explanations');
// Nothing has failed while a paid registration runs, so neither surface shows a failed read.
foreach([$optional,$needed,$paid,[...$optional,'complimentary'=>true]] as $running){
    foreach(['page'=>view('domains::show',['domain'=>$owned($running),'summary'=>$summary($running)]),'list'=>view('domains::index',['domains'=>new Illuminate\Pagination\LengthAwarePaginator([$summary($running)],1,25)])] as $surface=>$view){
        same(0,storefrontDom($view->render())->query('//*[@data-domains-tone="err" or @data-domains-tone="danger"]')->length,"No error on the $surface while a paid registration runs: ".($running['next']??'no step'));
    }
}
same('Paid. We’re finishing the registration.',DomainPage::notice($owned($optional),'/tickets/create')['text'],'Without the setup link the paid notice shows');
same('setup_required',OwnedDomains::orderStatus(['awaiting_payment',null],$d(['registrar_key'=>'namesilo']),$needed)[0],'Without default nameservers the owner must still finish setup');
$notice=DomainPage::notice($owned($paid),'/tickets/create');
same('Paid. We’re finishing the registration.',$notice['text'],'Paid notice says it plainly');
// slop-sweep: a complimentary order was never paid, so its notice says Complimentary, as staff and the invoice do.
same('Complimentary. We’re finishing the registration.',DomainPage::notice($owned([...$paid,'complimentary'=>true]),'/tickets/create')['text'],'Complimentary notice');
// ui-r17: Complimentary once. The page notice says it, so Expires doesn't; the list row has no notice, so its Expires says the notice's words.
$comp=[...$paid,'complimentary'=>true];
same([false,DomainListRow::AFTER['registration']],[($e=DomainPage::expires($owned($comp),$summary($comp),'/tickets/create'))['missing'],$e['value']],'The page Expires leaves Complimentary to the notice');
same('Complimentary. We’re finishing the registration.',DomainListRow::expires($summary($comp))['cause'],'The list row says registration is finishing');
$priced=static fn(array $order,string $price)=>new DomainSummary(...[...get_object_vars($summary($order)),'renewalPrice'=>$price,'complimentary'=>$price===\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::LABEL]);
same(null,DomainListRow::renewal($priced($comp,\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::LABEL))['note'],'A pending complimentary row says Complimentary once');
same(['Complimentary','Complimentary'],[\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::LABEL,DomainListRow::renewal($priced(['state'=>'active'],\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::LABEL))['note']],'Complimentary has no billing period');
same('$10.99 / year',DomainListRow::renewal($priced(['state'=>'active'],'$10.99'))['note'],'The paid renewal shows its annual rate');
same(\Paymenter\Extensions\Servers\Domains\Presentation\Missing::ticket('/tickets/create'),$notice['action'],'Paid notice says how to reach us');
// Work that is ours reads blue; amber is for a step the customer owns. The Off switch is the reason we give first.
$held=static fn(int|string|null $refused,?string $line=DomainPage::READ_BLOCKS,bool $team=true)=>new OwnedDomain('held.example','Active','good',null,'',null,['show'=>'/domains/1'],[],[],[],['contacts'=>['recordCheckHeld'=>$team]],false,changesUnavailable:$refused!==null,changesRefused:$refused,recordNotice:$line);
// A failed read has a line only while it stops a change, and the ticket only when our team must restart it.
same(null,DomainPage::notice($held(null,null),'/tickets/create'),'A failed read that blocks no change has no line, even when it needs our team');
same(['tone'=>'prog','text'=>DomainPage::READ_BLOCKS,'action'=>null],DomainPage::notice($held(null,team:false),'/tickets/create'),'A read that retries by itself offers no ticket');
same(\Paymenter\Extensions\Servers\Domains\Presentation\Missing::ticket('/tickets/create'),DomainPage::notice($held(null),'/tickets/create')['action'],'A read our team must restart offers the ticket');
$off=DomainPage::notice($held(DomainManagement::SWITCH_OFF),'/tickets/create');
same(['prog',false],[$off['tone'],in_array($off['text'],[null,'',DomainPage::READ_BLOCKS],true)],'The Off switch is named instead of a held read');
// Automatic retries keep paid customers reassured; only a stopped check needs the shared support notice.
foreach(['register'=>'registration','transfer'=>'transfer'] as $action=>$kind){
    foreach(['checked','deferred','scheduled','unavailable'] as $outcome){
        foreach([1793451600,null] as $retry){
            $pending=$op(['action'=>$action,'state'=>'uncertain','payload'=>['epp'=>'Good-Code-123'],
                'policy'=>['status_check'=>['outcome'=>$outcome,'next_at'=>$retry,'reason'=>'send_guard']]]);
            $order=OwnedDomains::order($d(['status'=>$kind==='transfer'?'transfer_pending':'registration_pending']),$pending,$invoice('paid'));
            $notice=DomainPage::notice($owned($order),'/tickets/create');
            if($retry!==null){
                expect(!isset($order['check']),'Scheduled retry keeps check details out of the customer order');
                $cell=DomainListRow::orderExpires([...$order,'complimentary'=>true]);
                expect(str_contains($cell['cause']??'',DomainPage::finishing($kind)),'Scheduled complimentary acquisition check leaves no customer action in the list');
                if($kind==='transfer'){expect(str_contains($cell['cause']??'',DomainPage::TRANSFER_TIME),'Scheduled complimentary transfer check keeps its completion estimate');}
                same(['prog','Paid. We’re finishing the '.$kind.'.'.($kind==='transfer'?' Most transfers finish within 5 to 7 days.':'')],[$notice['tone'],$notice['text']],'Automatic retry needs no customer action; a transfer says how long it takes');
            }else{
                same(\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::for($pending),$order['check'],'Stopped customer check uses the same words as staff');
                same('warn',$notice['tone'],'Stopped check points the customer to support');
            }
            same($retry,$pending->policy['status_check']['next_at'],'Customer presentation preserves staff scheduling facts');
        }
    }
}
$transferCredit=$credited('payment-credit-fee-placeholder.com','transfer','transfer_fee_absorbed','transfer_rejected');
same(['credited',0,1200,0],$transferCredit['money'],'The rejected transfer page shows the recorded credit amount');

// History: a Failed row has a reason and a next step, and every row can show its date.
$failure=new ReflectionMethod(OwnedDomains::class,'failure');
same('The registrar did not take this change.',$failure->invoke(null,$op(['safe_code'=>'management_provider_refused'])),'Refused change');
same('The registrar did not take this change. The customer can try again.',\Paymenter\Extensions\Servers\Domains\Staff\Requests\Labels::reason('management_provider_refused'),'Staff read the same sentence');
same('Not sent. Nothing changed at the registrar.',$failure->invoke(null,$op(['state'=>'rejected','safe_code'=>'management_unconfirmed','policy'=>['management'=>['action'=>'nameservers']]])),'Customers read the staff line for a change that never went out');
same('We couldn’t make this change.',$failure->invoke(null,$op(['safe_code'=>'anything_else'])),'Any other failure still gets a reason');
$domain=new OwnedDomain('order.example','Active','ok',null,'',null,['show'=>'/domains/1'],[['label'=>'Nameservers','state'=>'Failed','date'=>'2026-10-27','note'=>'The registrar refused this change.','retry'=>true],['label'=>'Contacts','state'=>'Under review','date'=>'2026-10-20']],[],[],[],false);
$table=storefrontDom(view('domains::partials.activity',['domain'=>$domain])->render());
$steps=$table->query('//ol[@class="domains-trace"]/li');
$word=fn($li)=>trim($table->query('./span[last()]',$li)->item(0)->textContent);
expect(str_contains($norm($steps->item(0)->textContent),'The registrar refused this change. Try again. Still stuck? Contact support')&&$word($steps->item(0))==='Failed','Failed step shows reason and next step');
same('Under review',$word($steps->item(1)),'Other steps end in their word');
// Without Edit, the customer is told to ask us, never to try again.
$noEdit=storefrontDom(view('domains::partials.activity',['domain'=>new OwnedDomain('order.example','Active','ok',null,'',null,['show'=>'/domains/1'],[['label'=>'Contacts','state'=>'Failed','date'=>'2026-10-27','note'=>'Not sent. Nothing changed at the registrar.','retry'=>false]],[],[],[],false)])->render());
$step=$norm($noEdit->query('//ol[@class="domains-trace"]/li')->item(0)->textContent);
expect(str_contains($step,'Not sent. Nothing changed at the registrar.')&&!str_contains($step,'Contact support')&&!str_contains($step,'Try again'),'History only says what happened to a failed change the customer can\'t send again');
$row=['id'=>75,'pending'=>false,'text'=>'Not sent. Nothing changed at the registrar.'.Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::TRY_AGAIN];
same('Not sent. Nothing changed at the registrar. Contact support to make this change.',OwnedDomains::askUs($row,false)['text'],'The row under a setting without Edit asks them to contact us');
same($row,OwnedDomains::askUs($row,true),'With Edit, the row keeps Try again');
$done=storefrontDom(view('domains::partials.activity',['domain'=>new OwnedDomain('order.example','Active','ok',null,'',null,['show'=>'/domains/1'],[['label'=>'Renewal','state'=>'Cancelled','date'=>'2026-10-27','note'=>'We added $1.00 to account credit.']],[],[],[],false)])->render());
$step=$norm($done->query('//ol[@class="domains-trace"]/li')->item(0)->textContent);
expect(str_contains($step,'We added $1.00 to account credit.')&&!str_contains($step,'Contact support')&&!str_contains($step,'Try again'),'A settled note asks for nothing more');
same(2,$table->query('//ol[@class="domains-trace"]/li[.//time]')->length,'Both steps show a date');
$nativeSuccessful=true;echo "Order payment checks passed.\n";
