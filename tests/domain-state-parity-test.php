<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The Domains list and the domain page agree on every status case,
// and a customer's services read together say what each says alone, in the same queries for 30 domains as for three.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/reminders.php';
require __DIR__.'/Support/owner-pages.php';
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainListRow, DomainPage, DomainStatus, Reader, StatusPill};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, StaffDomainInputs, StaffDomainStatus};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainSummaries, NativePresenter};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;

[$d,$invoice,$cycle]=$make(placeholderComFixtureName('state-parity-placeholder.com'));
$user=$d->service->user;$op=Operation::where('domain_id',$d->id)->whereIn('action',['register','transfer'])->sole();
$rows=['domain'=>(array)DB::table('domains_domains')->where('id',$d->id)->first(),'op'=>(array)DB::table('domains_operations')->where('id',$op->id)->first(),'cycle'=>(array)DB::table('domains_operations')->where('id',$cycle->id)->first(),
    'invoice'=>(array)DB::table('invoices')->where('id',$invoice->id)->first(),'order'=>(array)DB::table('invoices')->where('id',$op->invoice_id)->first()];
$start=$clock->instant;$expiry=$d->provider_expires_at->format('Y-m-d');
$requests=static fn(bool $on)=>fixtureRules($product->server, ['early_renewal'=>$on]);
$retire=static fn()=>(new Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles($bindings,$clock))->retireUnpaid($cycle->id);
$off=Crypt::encryptString(json_encode(['owner_auto_renew'=>false]));
// The renewal invoice as each view words it: paid, review, cancelled, closed, missing, or other (a due invoice, a planned date or nothing).
$listInvoice=static function(array $r):string {
    $note=(string)($r['note']??'');
    return match (true) { $r['invoiceMissing'] => 'missing', isset($r['noteState']) => 'review', $note===DomainPage::INVOICE['cancelled'] => 'cancelled',
        str_starts_with($note,DomainPage::PAID_LABEL.' '.strtolower(DomainPage::INVOICE['paid'])) => 'paid', str_starts_with($note,DomainPage::INVOICE['closed']) => 'closed', default => 'other' };
};
$pageInvoice=static fn(?array $r):string=>in_array($r['state']??null,['review','paid','cancelled','closed'],true)?$r['state']:'other';
$views=static function()use($d,$user,$clock,$owners,$listInvoice,$pageInvoice):array {
    // The same reads the Domains list and the domain page make: listed() for the rows, present() and one() for the page.
    $now=$clock->now()->getTimestamp();$all=(new DomainSummaries)->listed($user,$now);$row=$all['managed:'.$d->id]??null;
    $page=$owners->present($d->fresh());$summary=(new DomainSummaries)->one($user,(int)$d->id,$now);
    $renewalRows=$page->renewal!==''&&!$page->setupPending;$pill=StatusPill::owned($page,$summary);
    $detail=['pill'=>[$pill['label'],$pill['tone'],$pill['reason']],'renewal'=>$renewalRows?($page->autoRenew?($page->autoRenew['enabled']?'On':'Off'):$page->renewal):null,
        'invoice'=>$pageInvoice(DomainPage::slots($page,$summary,'/support')['invoice']??null),'expires'=>$page->expiry];
    if ($row===null) { return ['list'=>null,'detail'=>$detail]; }
    $listPill=StatusPill::summary($row);$renewal=DomainListRow::renewal($row);
    return ['list'=>['pill'=>$listPill?[$listPill['label'],$listPill['tone'],$listPill['reason']]:null,'renewal'=>$renewal['value'],'invoice'=>$listInvoice($renewal),
        'expires'=>$row->expiry?substr($row->expiry,0,10):null],'detail'=>$detail];
};
$reset=static function()use($d,$op,$cycle,$invoice,$rows,$clock,$start,$requests):void {
    $requests(true);
    DB::table('domains_domains')->where('id',$d->id)->update($rows['domain']);DB::table('domains_operations')->where('id',$op->id)->update($rows['op']);
    // A retirement case leaves terminal proof on the renewal; the restored row starts without it.
    DB::table(Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema::EVIDENCE)->where('operation_id',$cycle->id)->delete();
    DB::table('domains_operations')->where('id',$cycle->id)->update($rows['cycle']);DB::table('invoices')->where('id',$invoice->id)->update($rows['invoice']);DB::table('invoices')->where('id',$op->invoice_id)->update($rows['order']);
    DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->delete();$clock->instant=$start;
};
$adopt=static function(bool $stop)use($d,$clock,$user):void {
    $row = clone $d; $row->snapshot = ['holding' => ['do_not_renew' => $stop]];
    DB::table('domains_domains')->where('id',$d->id)->update(['provenance'=>'adopted','snapshot'=>$row->getAttributes()['snapshot']]);
};
// An open order: the registration is pending with its request and invoice in these states.
$order=static fn(string|array $state,string $paid)=>function()use($d,$op,$cycle,$state,$paid):void {
    DB::table('domains_operations')->where('id',$cycle->id)->update(['authority_generation'=>0]);
    DB::table('domains_domains')->where('id',$d->id)->update(['status'=>'registration_pending','provider_expires_at'=>null]);
    DB::table('domains_operations')->where('id',$op->id)->update(is_array($state)?$state:['state'=>$state,'safe_code'=>$state==='rejected'?'provider_refused':null]);
    DB::table('invoices')->where('id',$op->invoice_id)->update(['status'=>$paid]);
};
// case => change. Each case starts from an active domain with an issued, unpaid renewal invoice.
$cases=[
    'renewal due'=>fn()=>null,
    'renewal paid'=>function()use($invoice,$cycle){DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);DB::table('domains_operations')->where('id',$cycle->id)->update(['state'=>'queued']);},
    'renewal invoice cancelled, unpaid'=>fn()=>DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'cancelled']),
    'renewal invoice cancelled after a payment'=>function()use($invoice,$cycle){DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'cancelled']);
        DB::table('invoice_transactions')->insert(['invoice_id'=>$invoice->id,'amount'=>$cycle->amount,'fee'=>'0.00','status'=>'succeeded','created_at'=>now(),'updated_at'=>now()]);},
    'renewal closed without its retirement record'=>function()use($invoice,$cycle,$clock){DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'cancelled']);
        DB::table('domains_operations')->where('id',$cycle->id)->update(['state'=>'rejected','safe_code'=>'renewal_cancelled_unpaid','completed_at'=>$clock->now()]);},
    // The cutoff's closed state over a charged receipt: billing refuses a complimentary close it cannot match, so both views check it.
    'complimentary renewal closed over a charged receipt'=>function()use($invoice,$cycle,$clock){DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);$closed=Operation::findOrFail($cycle->id);
        $closed->forceFill(['funding_basis'=>'complimentary','state'=>'rejected','safe_code'=>\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::RENEWAL_CLOSED,'completed_at'=>$clock->now()])->saveQuietly();},
    'renewal sent, not confirmed'=>fn()=>DB::table('domains_operations')->where('id',$cycle->id)->update(['state'=>'uncertain']),
    'renewal due, auto-renew off'=>fn()=>DB::table('domains_domains')->where('id',$d->id)->update(['renewal_policy'=>$off]),
    'renewal due past expiry'=>function()use($clock,$expiry){$clock->instant=new DateTimeImmutable($expiry.'T12:00:00Z');},
    'renewal paid past expiry'=>function()use($clock,$expiry,$invoice,$cycle){DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);
        DB::table('domains_operations')->where('id',$cycle->id)->update(['state'=>'queued']);$clock->instant=new DateTimeImmutable($expiry.'T12:00:00Z');},
    'no expiry with a renewal'=>fn()=>DB::table('domains_domains')->where('id',$d->id)->update(['provider_expires_at'=>null]),
    'unreadable renewal settings'=>fn()=>DB::table('domains_domains')->where('id',$d->id)->update(['renewal_policy'=>'not-encrypted']),
    'unreadable renewal settings, renewal paid'=>function()use($d,$invoice,$cycle){DB::table('domains_domains')->where('id',$d->id)->update(['renewal_policy'=>'not-encrypted']);
        DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);DB::table('domains_operations')->where('id',$cycle->id)->update(['state'=>'queued']);},
    'expired'=>fn()=>DB::table('domains_domains')->where('id',$d->id)->update(['provider_expires_at'=>(new DateTimeImmutable($expiry))->modify('-60 days')->format('Y-m-d')]),
    'redemption'=>function()use($d,$clock,$expiry){$clock->instant=(new DateTimeImmutable($expiry.'T12:00:00Z'))->modify('+40 days');
        DB::table('domains_domains')->where('id',$d->id)->update(['observation'=>Crypt::encryptString(json_encode(['redemption'=>['identity'=>ObservationRecords::identity($d),'expiry'=>$expiry]]))]);},
    'cancelled'=>fn()=>DB::table('domains_domains')->where('id',$d->id)->update(['status'=>'cancelled']),
    'unknown status'=>fn()=>DB::table('domains_domains')->where('id',$d->id)->update(['status'=>'not_a_status']),
    'renewal retired unpaid, renewals by request off'=>function()use($retire,$requests){$retire();$requests(false);},
    'adopted, no renewal invoice yet'=>function()use($d,$cycle,$adopt){$adopt(false);DB::table('domains_operations')->where('id',$cycle->id)->update(['operation_key'=>'renew:'.$d->id.':g0:2020-01-01','base_expires_at'=>'2020-01-01 00:00:00']);},
    'renewal invoice not issued on time'=>function()use($d,$cycle,$clock,$expiry){DB::table('domains_operations')->where('id',$cycle->id)->update(['operation_key'=>'renew:'.$d->id.':g0:2020-01-01','base_expires_at'=>'2020-01-01 00:00:00']);
        $clock->instant=(new DateTimeImmutable($expiry.'T12:00:00Z'))->modify('-2 days');},
    'adopted, renewal due'=>fn()=>$adopt(false),
    'adopted, do not renew'=>fn()=>$adopt(true),
    'order unpaid'=>$order(StoredWait::seed('payment'),'pending'),
    'order paid'=>$order('queued','paid'),
    'order invoice cancelled'=>$order(StoredWait::seed('payment'),'cancelled'),
    'order failed'=>$order('rejected','paid'),
    'renewal off, expiring soon'=>function()use($d,$off,$clock,$expiry){DB::table('domains_domains')->where('id',$d->id)->update(['renewal_policy'=>$off]);$clock->instant=new DateTimeImmutable($expiry.'T12:00:00Z');$clock->instant=$clock->instant->modify('-10 days');},
];
// Another domain of this customer in the same state: its service, requests and invoices as they are now.
$copied=0;$copy=static function(int $from)use(&$copied):int {
    $insert=static fn(string $table,object $row,array $set)=>DB::table($table)->insertGetId([...array_diff_key((array)$row,['id'=>1]),...$set]);
    $source=DB::table('domains_domains')->where('id',$from)->first();$n=++$copied;
    $service=$insert('services',DB::table('services')->where('id',$source->service_id)->first(),[]);
    $domain=$insert('domains_domains',$source,['service_id'=>$service,'domain'=>$name='copy-'.$n.'-'.$source->domain,'reservation_name'=>$source->reservation_name===null?null:$name]);
    foreach (DB::table('domains_operations')->where('domain_id',$from)->orderBy('id')->get() as $request) {
        $bill=$insert('invoices',DB::table('invoices')->where('id',$request->invoice_id)->first(),['number'=>'copy-'.$n.'-'.$request->id]);
        foreach (DB::table('invoice_transactions')->where('invoice_id',$request->invoice_id)->get() as $paid) { $insert('invoice_transactions',$paid,['invoice_id'=>$bill]); }
        $line=$insert('invoice_items',DB::table('invoice_items')->where('id',$request->invoice_item_id)->first(),['invoice_id'=>$bill,'reference_id'=>$service]);
        $key=str_replace(':'.$from.':',':'.$domain.':',$request->operation_key);
        $insert('domains_operations',$request,['domain_id'=>$domain,'service_id'=>$service,'invoice_id'=>$bill,'invoice_item_id'=>$line,'operation_key'=>$key===$request->operation_key?$key.':copy-'.$n:$key]);
    }
    return $domain;
};
$services=static fn(array $ids)=>DB::table('domains_domains')->whereIn('id',$ids)->orderBy('id')->pluck('service_id')->all();
$presenter=app()->makeWith(NativePresenter::class,['owned'=>$owners]);$copies=$apart=[];
foreach ([null=>['action_required','warn'],'email'=>['suspended','err'],'contacts'=>['suspended','err']] as $cause=>[$key,$tone]) {
    $domain=$d->fresh();
    $v=['required'=>$cause!=='contacts','suspension'=>$cause?:null,'email'=>$cause==='contacts'?null:'owner@example.test','due'=>$cause?null:'2027-01-04'];
    $facts=['name'=>$domain->domain,'generation'=>$domain->authority_generation,'account_fingerprint'=>$domain->account_fingerprint,'owned'=>true,'verification'=>$v];
    $domain->update(['observation'=>['facts'=>$facts]]);
    $page=$owners->present($domain->fresh());$row=(new DomainSummaries)->one($user,(int)$d->id,$clock->now()->getTimestamp());
    $card=$presenter->listed($user)[$d->id]['status'];
    same([$key,$key,$tone,$v['email'],$v['due']],[StatusPill::key($row->statusState),$card['key'],$card['tone'],$page->verification['email']??null,DomainPage::slots($page,$row,null)['verify_by']['date']??null],'Same current contact check for each reader');
    // The saved cause reaches the reason on both lists. The staff Note says it only with nothing of its own: this domain's unpaid renewal comes first.
    $reason=$cause?DomainStatus::SUSPENDED[$cause]:DomainStatus::STATES['verify_email'][1];$withRenewal=DomainDecisions::status($contactFresh=$domain->fresh());$alone=DomainDecisions::status($contactFresh,['renewal'=>null]+StaffDomainInputs::for([$contactFresh])[$contactFresh->id]);
    same([$reason,$reason,StaffDomainStatus::sentence((string)$withRenewal['step'])],[StatusPill::summary($row)['reason'],DomainDecisions::note($alone,null)['text'],DomainDecisions::note($withRenewal,null)['text']],'The contact reason on both lists, never over a staff step: '.$cause);
    // The requirement and the address are separate facts: an unread address never hides the step, and is never guessed.
    foreach ([$page->verification,['email'=>null]+$page->verification] as $check) {
        foreach ([Reader::Customer,Reader::Staff] as $reader) {
            $step=DomainPage::verification($check,$reader);
            expect($step!==null&&str_contains($step,'owner@example.test')===isset($check['email']),'A known contact step is said with or without its address');
        }
    }
    $reset();
}
$drift=[];$seen=['invoice'=>[],'pill'=>[]];
foreach ($cases as $case=>$change) {
    $reset();$change();$copies[$case]=$copy((int)$d->id);
    // Beside every state so far, at this case's time.
    $together=$presenter->services($user,$services([$d->id,...$copies]));
    foreach ($services([$d->id,$copies[$case]]) as $id) { if ($together[$id]!=$presenter->service($user,$id)) { $apart[]=$case; } }
    $v=$views();$seen['invoice'][$v['detail']['invoice']]=true;$seen['pill'][$v['detail']['pill'][0]]=true;
    if ($v['list']===null) { $drift[]=$case.': missing from the list'; continue; }
    foreach (['pill','invoice','expires'] as $axis) { if ($axis==='invoice'&&$v['list'][$axis]==='missing'&&$v['detail'][$axis]==='other') { continue; } if ($v['list'][$axis]!==$v['detail'][$axis]) { $drift[]=$case.' '.$axis.': list '.json_encode($v['list'][$axis]).' page '.json_encode($v['detail'][$axis]); } }
    if ($v['detail']['renewal']!==null && $v['list']['renewal']!==$v['detail']['renewal']) { $drift[]=$case.' renewal: list '.json_encode($v['list']['renewal']).' page '.json_encode($v['detail']['renewal']); }
}
same([],$drift,'The list and the domain page agree: '.implode('; ',$drift));
// The cases reach every invoice word and a spread of statuses, so agreement is not two blank views.
// Renewal did not finish needs a real complimentary checkout; complimentary-renewal-cutoff-test checks both views share it.
$tokens=array_keys($seen['invoice']);sort($tokens);
same(['cancelled','other','paid','review'],$tokens,'Every renewal invoice word is covered: '.implode(', ',$tokens));
expect(count($seen['pill'])>=8,'The cases cover many statuses: '.implode(', ',array_keys($seen['pill'])));
$reset();$together=$presenter->services($user,$services($copies));
foreach (array_combine(array_keys($copies),$services($copies)) as $case=>$id) { if ($together[$id]!=$presenter->service($user,$id)) { $apart[]=$case.', in the full list'; } }
same([],$apart,'A domain read with others is the domain read alone: '.implode('; ',$apart));
// Compare separate requests so neither starts with the other list's settings.
$queries=static function(array $ids)use($presenter,$user):int {
    app()->forgetScopedInstances();
    DB::flushQueryLog();DB::enableQueryLog();$read=count($presenter->services($user,$ids));$count=count(DB::getQueryLog());DB::disableQueryLog();same(count($ids),$read,'Every domain is read');return $count;
};
$three=array_values(array_intersect_key($copies,['renewal due'=>1,'order unpaid'=>1,'adopted, renewal due'=>1]));$thirty=$three;
// The same current rows are available to a theme, including an order with no expiry yet.
$clock->instant=(new DateTimeImmutable($expiry.'T12:00:00Z'))->modify('-10 days');
$other=$copy($d->id);
DB::table('domains_domains')->where('id',$other)->update(['user_id'=>$staff->id]);
$listed=static function()use($user,$presenter):array {
    app()->forgetScopedInstances();
    DB::flushQueryLog();DB::enableQueryLog();$rows=$presenter->listed($user);$count=count(DB::getQueryLog());DB::disableQueryLog();
    return [$rows,$count];
};
[$current,$before]=$listed();
expect(!isset($current[$other]) && !isset($current[$copies['cancelled']]),'Current rows exclude another owner and an ended domain');
foreach (['renewal due'=>'active','expired'=>'expired','order unpaid'=>'unpaid','renewal off, expiring soon'=>'active'] as $case=>$state) {
    $id=$copies[$case];$row=$current[$id];
    same([$id,route('domains.domains.show',$id),$state],[$row['id'],$row['url'],$row['status']['key']],$case.' links to its own domain with the list status');
}
same(null,$current[$copies['order unpaid']]['expires']['day'],'An unpaid order has no expiry');
$soon=$current[$copies['renewal off, expiring soon']]['expires'];
same([$expiry,'warn',10],[$soon['day'],$soon['tone'],$soon['daysLeft']],'An approaching expiry keeps its calendar day and warning');
for ($i=1;$i<10;$i++) { foreach ($three as $from) { $thirty[]=$copy($from); } }
[$larger,$after]=$listed();
same([count($current)+27,$before],[count($larger),$after],'Adding 27 domains costs no more queries within a list batch');
$reset();
[$few,$many]=[$queries($services($three)),$queries($services($thirty))];
same([30,$few],[count($thirty),$many],'Thirty domains take as many queries as three');
DB::flushQueryLog();DB::enableQueryLog();same([[],1],[$presenter->services($user,[0]),count(DB::getQueryLog())],'Services without a domain cost one query');DB::disableQueryLog();
// Where the owner can request a new invoice, the page's Renew now form replaces the settled invoice's word; the list keeps the word.
$reset();$retire();$v=$views();$page=$owners->present($d->fresh());
same(['cancelled','other'],[$v['list']['invoice'],$v['detail']['invoice']],'A retired invoice reads cancelled on the list; the page offers the form instead');
expect(isset($page->renewNow['url']),'The page offers Renew now for the retired invoice');
$reset();
echo "Domain state parity passed\n";$nativeSuccessful=true;
