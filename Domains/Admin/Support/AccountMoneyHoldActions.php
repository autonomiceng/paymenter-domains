<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row,Value};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\{Reader,State};
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Services\AccountMoneyHolds, Services\StaffOperationReview};
final class AccountMoneyHoldActions
{
    /** The Billing notice's id, so the request page's Payment row can link to it. */
    public const ANCHOR='notice-account-hold';
    /** Every open hold, oldest first, so staff release each one. The first is the Billing notice: what was lost, when the hold
     * started, when to release it, with Release hold. Each later hold is a row under it in the same words, with its own Release hold.
     * $release: the page's cached Release hold action by name, when this reader may release it. @return list<Row> */
    public static function notices(Domain $d, ?callable $release=null): array { return self::rows(self::open($d->id),$release); }
    /** The same notice and rows on the customer's admin page, for every open hold on their domains. @return list<Row> */
    public static function customerNotices(int $customer, ?callable $release=null): array { return self::rows(self::open(customer:$customer),$release); }
    /** @return list<Row> */
    private static function rows(\Illuminate\Support\Collection $alerts, ?callable $release): array
    {
        return $alerts->map(function(object $alert,int $i)use($release): Row {
            $op=Operation::find($alert->operation_id);
            $lost=$op?AccountMoneyHolds::lost($op,(string)$alert->alert_key):null;
            // The Billing notice is where the hold shows on every domain page, so it opens with the shared cause, naming the amount and invoice when known.
            $cause=\Paymenter\Extensions\Servers\Domains\Services\ObligationAlerts::LABELS['account_money_hold'];
            if($lost!==null&&$op?->invoice_id){$cause=str_replace('a payment was',MoneyDisplay::charge($lost).' on '.Facts::invoiceName((int)$op->invoice_id).' was',$cause);}
            $action=$release?$release('release_money_hold_'.$alert->id):null;
            // The reason and recovery stay in the sentence; when the hold began goes on the staff line (mock), and the notice adds what every hold stops.
            $value=Value::state(State::NeedsReview,Reader::Staff,$cause.' '.($op?self::recovery($op,(string)$alert->alert_key):self::UNREADABLE))->when((int)$alert->first_seen,'Held since');
            if($i>0){return Row::make('Account hold',$value)->key('row-account-hold-'.$alert->id)->actions(...array_filter([$action]));}
            return Row::notice('account-hold',$value->note('Domain payouts and new domain orders for this customer wait; renewals within paid terms continue.'),$action)->target();
        })->all();
    }
    /** Open holds on one domain, or on every domain the customer owns. */
    private static function open(?int $domain=null, ?int $customer=null): \Illuminate\Support\Collection
    {
        return DB::table('domains_obligation_alerts as a')->where('a.code','account_money_hold')->whereNull('a.resolved_at')
            ->when($domain!==null,fn($q)=>$q->where('a.domain_id',$domain))
            ->when($customer!==null,fn($q)=>$q->join('domains_domains as d','d.id','=','a.domain_id')->where('d.user_id',$customer))
            ->orderBy('a.id')->get(['a.*']);
    }
    public static function customerHeld(int $customer): bool { return self::open(customer:$customer)->isNotEmpty(); }
    private const UNREADABLE="Recovery amounts can't be read. Check the invoice.";
    /** What recovery settled, so staff know what is still to repay before Release hold. One sentence, no dispute id. */
    private static function recovery(Operation $op, string $key): string
    {
        $r=AccountMoneyHolds::recovery($op,$key);
        $money=fn(?int $minor)=>MoneyDisplay::charge((int)$minor);
        if($r===null){
            $name=$op->invoice_id?Facts::invoiceName((int)$op->invoice_id):null;
            return $name===null?self::UNREADABLE:"Recovery amounts can't be read. Check ".(ctype_digit($name)?'invoice #'.$name:$name).'.';
        }
        if($r['pending']){return 'Recovery is not finished, so the amount still to repay is not known yet.';}
        if((int)$r['owed_minor']===0){return 'Nothing already returned from this payment is owed back.';}
        return $money($r['owed_minor']).' already returned from this payment is owed back: '.$money($r['removed_minor']).' was taken from unused credit and '
            .$money($r['remainder_minor']).' is still to repay.';
    }
    public static function actions(Domain $d): array { return self::releases(self::open($d->id)); }
    public static function customerActions(int $customer): array { return self::releases(self::open(customer:$customer)); }
    private static function releases(\Illuminate\Support\Collection $alerts): array
    {
        $staff=Auth::user();
        try{StaffOperationReview::requirePermission($staff,'release',null);}catch(\DomainException){return [];}
        return $alerts->map(fn($alert)=>Action::make('release_money_hold_'.$alert->id)->label('Release hold')->requiresConfirmation()->modalHeading('Release hold')
                ->modalSubmitActionLabel('Release hold')->modalDescription('Releases the account hold. The dispute and any money still owed stay on the invoice.')
                ->action(function()use($alert):void {
                    try{AccountMoneyHolds::release(Auth::user(),(int)$alert->id);Notification::make()->success()->title('Hold released')->send();}
                    catch(\Throwable){Notification::make()->danger()->title("Couldn't release hold")->body('Reload the page and try again.')->send();}
                }))->all();
    }
}
