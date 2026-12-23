<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
expect(is_file(__DIR__.'/../Domains/Money/Complimentary/ComplimentaryAccounts.php'),'Account complimentary renewal must be implemented');
// Native checkout, invoice observers and retained financial locks require the real Paymenter fixture.
require __DIR__.'/Support/renewal-execution.php';
use App\Models\{Invoice,Role};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\RenewalFunding;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\{
    ComplimentaryAccounts, ComplimentaryCosts, ComplimentaryInvoices,
};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
$staff=commerceUser();$role=Role::create(['name'=>'Complimentary funding','permissions'=>['admin.domains.manage','admin.domains.fund','admin.domains.costs']]);$staff->update(['role_id'=>$role->id]);
$enable=fn()=>ComplimentaryAccounts::set($user->id,$staff,true,'Staff account gift',$clock);
$disable=fn()=>ComplimentaryAccounts::set($user->id,$staff,false,'Gift ended',$clock);
[$op,$d,$b,$invoice]=$makeRenewal(placeholderComFixtureName('account-renew-placeholder.com'),false,1,false,$enable);
same(['complimentary','queued','0.00','paid',0.0,0],[$op->funding_basis,$op->state,$op->amount,$invoice->status,(float)$invoice->total,$invoice->transactions()->count()],'Renewal is complimentary with a paid zero receipt');
$op->update(['state'=>'held','safe_code'=>'registrar_balance_insufficient_or_unknown']);DB::table('domains_operations')->where('id',$op->id)->update(['deadline_at'=>$clock->now()->getTimestamp()]);
// The same native sweep must refuse sent/uncertain attempts and damaged receipts.
$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole();$virgin=$op->fresh()->getRawOriginal();
foreach(['attempt','state'] as $field){
    // A sealed renewal is compared by its typed seal and held state, an uncertain one by its state column.
    $kept=static function()use($field,$op):mixed{
        if($field!=='attempt'){return $op->fresh()->getRawOriginal($field);}
        $seal=renewalAttempt($op);
        return [$op->fresh()->state,$seal===null?null:[$seal->claimKey(),$seal->sentAt()?->getTimestamp(),$seal->authorizedCost()?->amount,$seal->authorizedCost()?->currency,$seal->mode(),$seal->sendState(),$seal->replyRecord()]];};
    $check=static function()use($field,$op,$account,$clock,$nativeMoney,$kept):void{$value=$kept();$before=$nativeMoney();
        if($field==='attempt'){expect($value[0]==='held'&&$value[1]!==null,'The swept renewal is held and sealed');}
        \Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now());
        same($value,$kept(),'Sent/uncertain renewal remains open: '.$field);same($before,$nativeMoney(),'Unresolved renewal moves no money');};
    if($field==='attempt'){withSealedRenewal($op,$check,at:$clock->now());continue;}
    DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'uncertain']);$check();
    DB::table('domains_operations')->where('id',$op->id)->update($virgin);
}
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'pending']);
\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now());same('held',$op->fresh()->state,'Damaged zero receipt cannot close');
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);
$before=$nativeMoney();$account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->sole();
\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now());
same('rejected',$op->fresh()->state,'Elapsed unsent complimentary renewal closes');
same('paid',$invoice->fresh()->status,'The zero receipt stays Paid at cutoff');
same($before,$nativeMoney(),'Cutoff returns no money and invents no payment');
\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now());same($before,$nativeMoney(),'Repeat cutoff is money-idempotent');
require __DIR__.'/Support/owner-pages.php';
$dto=$owners->present($d->fresh());$next=Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::slots($dto,null,'/support')['Invoice']??null;
expect(str_contains($next['value']??'','Renewal did not finish'),'Closed complimentary renewal is an outcome, not a pending check');
expect(($next['support']??false)&&!str_contains(json_encode($next),'nothing you need to do'),'Closed renewal offers support');
$summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,$d->id,$clock->now()->getTimestamp());
expect($summary!==null,'Native list summary exists');$row=Paymenter\Extensions\Servers\Domains\Presentation\DomainListRow::renewal($summary);
expect(str_contains(json_encode($row),'Renewal did not finish')&&!str_contains(json_encode($row),'Under review'),'List and page share the closed outcome');
$html=view('domains::management.owner-slots',['domain'=>$dto,'summary'=>$summary,'support'=>'/support','keys'=>['auto-renew'=>'synthetic','renew'=>'synthetic']])->render();expect(str_contains($html,'Renewal did not finish')&&!str_contains($html,'Renewal being checked'),'Native owner Blade uses the terminal renewal outcome');
// The owner's real Off switch keeps the closed outcome on the list, with the actual Off value; On returns it.
$preference=new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\OwnerAutoRenew($clock);app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
foreach([false,true] as $on){
    $preference->set($user,$d->id,$on);same($on,$d->fresh()->renewal_policy['owner_auto_renew'],'Owner switch saved: '.($on?'On':'Off'));
    $summary=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,$d->id,$clock->now()->getTimestamp());
    $row=Paymenter\Extensions\Servers\Domains\Presentation\DomainListRow::renewal($summary);
    same([$on?'On':'Off','Renewal did not finish. Contact support.'],[$row['value'],$row['note']],'Closed renewal list row keeps the outcome with auto-renew '.($on?'On':'Off'));
    $list=preg_replace('/\s+/',' ',html_entity_decode(strip_tags(view('domains::index',['domains'=>new Illuminate\Pagination\LengthAwarePaginator([$summary],1,25)])->render()),ENT_QUOTES));
    expect(str_contains($list,'Renewal did not finish. Contact support.')&&!str_contains($list,'Cancels'),'Rendered list shows the closed outcome with auto-renew '.($on?'On':'Off'));
}
same($before,$nativeMoney(),'Rendering preserves Paid zero receipt and money history');same(0,$state->writes,'Closed renewal sends nothing');
// Enom refused our account on a free renewal with no late or funds date. It closes once it can no longer be sent, and not before.
require __DIR__.'/Support/registration-refusal-reply.php';
$disable();[$op,$d,$b,$invoice]=$makeRenewal(placeholderComFixtureName('account-renew-refused-placeholder.com'),false,1,false,$enable);$state->writeReply=$accountRefusal('Extend');$before=$nativeMoney();
$seen=static fn():array=>[$op->fresh()->state,$op->fresh()->safe_code,$invoice->fresh()->status,$state->writes];
checkedAttempt(['held','registrar_refused_account','paid',1],static fn()=>[$runRenewal($op,$b),\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now())],$seen,'The refused free renewal waits while it can still be sent');
$clock->instant=new DateTimeImmutable('2027-10-19T00:00:00Z');
checkedAttempt(['rejected','renewal_funds_expired','paid',1],static fn()=>\Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits::sweep($account,$clock->now()),$seen,'It closes by itself once it is too late');
same($before,$nativeMoney(),'Closing it moves no money');
echo "Complimentary renewal cutoff preserves Paid receipt\n";$nativeSuccessful=true;
