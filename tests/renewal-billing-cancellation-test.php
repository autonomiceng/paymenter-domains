<?php
// Enom 444f31c/b561b9f domain-billing and billing-integration scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/reconciliation-fixture.php';
use App\Models\{Invoice, Service};
use Illuminate\Support\Facades\{Artisan, DB, Queue};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation, Price};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainListRow, DomainPage};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;

$guard = new NativeDomainGuard(new HolderPricing(), $clock); $guard->boot(); $guard->boot();
$billing = new DomainBilling($bindings, $guard, $clock,catalogue: $GLOBALS['caps']??null); Queue::fake();
[$original]=$prepare(placeholderComFixtureName('billing-cancellation-placeholder.com'));
same('succeeded',$reconcile->run($original->id)->state,'Real completed cancellation anchor');
$d=$original->domain()->firstOrFail();$s=$d->service;
$server = $product->server; $setting = static fn ($key, $value) => $server->settings()->updateOrCreate(['key' => $key], ['value' => $value, 'type' => 'boolean']);
$setting('domains_billing_enabled',true);$setting('domains_manual_renewals_enabled',false);
require __DIR__.'/Support/cancelled-billing.php';
// A cancelled renewal invoice reads cancelled only while the renewal is proven unpaid and unsent. Otherwise it stays under review with its registrar check.
require __DIR__.'/Support/owner-pages.php';
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');
$o=$otherSource->domain()->firstOrFail();$cycle=Operation::where('domain_id',$o->id)->where('action','renew')->sole();$raw=$cycle->getRawOriginal();
DB::table('invoices')->where('id',$cycle->invoice_id)->update(['status'=>'cancelled']);
app('view')->share('keys',array_fill_keys(['setup','recovery','code','renew','auto-renew',...\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController::ACTIONS],str_repeat('a',64)));
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
$views=static function()use($owners,$o,$user,$clock):array {
    $dto=$owners->present($o->fresh());$summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,$o->id,$clock->now()->getTimestamp());
    return [$dto,$summary,DomainListRow::renewal($summary)['note']??null,domainPage(view('domains::show',['domain'=>$dto,'summary'=>$summary])->render())];
};
$ledger=static fn():string=>serialize([DB::table('invoices')->get(),DB::table('invoice_items')->get(),DB::table('invoice_transactions')->get(),DB::table('credits')->get(),Operation::all()->map->getRawOriginal()->all()]);
[$dto,,$note]=$views();
same([['status'=>'cancelled'],DomainPage::INVOICE['cancelled']],[$dto->renewNow,$note],'Unpaid unsent renewal shows its cancelled invoice on page and list');
$payment=DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$cycle->invoice_id,'amount'=>$cycle->amount,'fee'=>'0.00','status'=>'succeeded','created_at'=>now(),'updated_at'=>now()]);
[$dto,,$note]=$views();
same(['review',DomainPage::PAID_LABEL.': '.DomainPage::INVOICE['review']],[$dto->renewNow['status']??null,$note],'A cancelled invoice with payment history stays under review');
$cycle->update(['state'=>'uncertain','policy'=>[...$cycle->policy,'status_check'=>['outcome'=>'awaiting_answer','answer_after'=>$clock->now()->modify('+1 day')->getTimestamp()]]]);
$before=$ledger();
[$dto,$summary,$note,$page]=$views();
same(['review',DomainPage::PAID_LABEL.': '.DomainPage::INVOICE['review']],[$dto->renewNow['status']??null,$note],'A sent renewal with a cancelled invoice stays under review on page and list');
[$confirming,$wait]=explode('. ',DomainPage::notice($dto,'/support',$summary)['text'],2);
same(['review',true],[$page['invoice']['state'],str_contains($page['notice']['text'],$confirming)],'The page keeps the registrar check, not a cancelled invoice');

// A nameserver step stays on the page, with its action, beside the renewal check.
$shown=new ($dto::class)(...array_replace(get_object_vars($dto),['dnsCorrection'=>true]));
$notice=DomainPage::notice($shown,'/support',$summary);
expect(strpos($notice['text'],$confirming)>0&&!str_contains($notice['text'],$wait),'Nameserver correction leads, with the renewal check beside it');
same(isset($shown->management['nameservers'])?$shown->actions['show'].'?edit=nameservers#edit-nameservers':'/support',$notice['action']['url']??null,'Nameserver correction keeps its step');
$drawn=domainPage(view('domains::show',['domain'=>$shown,'summary'=>$summary])->render());
expect($drawn['notice']['links']!==[]&&strpos($drawn['notice']['text'],$confirming)>0,'Rendered nameserver correction includes the registrar check and its action');
expect($drawn['invoice']['state']==='review'&&!str_contains($drawn['invoice']['text'],$wait),'Nameserver correction: the renewal row does not say no action is needed');
same($before,$ledger(),'Page, list and notices are read-only');
DB::table('invoice_transactions')->where('id',$payment)->delete();DB::table('domains_operations')->where('id',$cycle->id)->update($raw);
echo "Native cancellation billing passed\n";$nativeSuccessful=true;
