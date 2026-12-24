<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use App\Admin\Resources\ServiceResource;
use App\Models\{Invoice,Service,User};
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row,Value};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Reader,StaffTime,State};
use Paymenter\Extensions\Servers\Domains\Presentation\Codes\InvoiceStatus;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{Facts, Sheet};
use Paymenter\Extensions\Servers\Domains\Money\{Returns\AccountMoneyHolds,StripeGateway};
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
final class AccountMoneyHoldActions
{
    public const ANCHOR='notice-account-hold';
    public static function notices(Domain $d, ?callable $release=null): array { return self::customerNotices((int)$d->user_id,$release); }
    public static function customerNotices(int $customer, ?callable $release=null): array
    {
        try { $holds=self::open($customer); }
        catch (\Throwable) { return [Row::notice('account-hold',Value::state(State::CouldntRead,Reader::Staff,AccountMoneyHolds::UNAVAILABLE))->target()]; }
        $rows=[];
        foreach($holds as $i=>$hold){
            $key=AccountMoneyHolds::key($hold['dispute']);
            $action=$release?$release('release_money_hold_'.$key):null;
            $value=Value::state(State::NeedsReview,Reader::Staff,AccountMoneyHolds::cause($hold));
            $rows[]=$i>0?Row::make('Account hold',$value)->key('row-account-hold-'.$key)->actions(...array_filter([$action]))
                :Row::notice('account-hold',$value->note('This hold blocks new orders and domain payouts.'),$action)->target();
            if($hold['bill_invoice_id']!==null){$rows[]=self::bill((int)$hold['bill_invoice_id'],$key);}
        }
        try { $held=$holds?StripeGateway::heldServices(User::findOrFail($customer)):[]; }
        catch (\Throwable) { $held=[];$rows[]=Row::make('Suspended',Value::state(State::CouldntRead,Reader::Staff,'Ask your site admin to check the payment extension.'))->key('row-hold-services'); }
        foreach(Service::with(['product','properties'])->whereKey($held)->orderBy('id')->get() as $service){
            $url=ServiceResource::canEdit($service)?Facts::url(fn()=>ServiceResource::getUrl('edit',['record'=>$service])):null;
            $rows[]=Row::make('Suspended',Value::fact(Fact::entered(self::hosting($service))))->key('row-hold-service-'.$service->id)
                ->actions(Sheet::link('hold_service_'.$service->id,'Open service',$url));
        }
        return $rows;
    }
    /** "Gold Web Hosting (example.com)", or the service's own label when it has no domain. */
    private static function hosting(Service $service): string
    {
        $domain=trim((string)$service->properties->firstWhere('key','domain')?->value);
        return $domain===''?$service->label:$service->product->name.' ('.$domain.')';
    }
    private static function releaseNote(int $customer,array $hold): string
    {
        try { $bill=AccountMoneyHolds::suspensionBill(User::findOrFail($customer),$hold); } catch (\Throwable) { $bill=null; }
        return 'Releasing the hold doesn’t settle a dispute or pay an invoice.'.($bill===null?'':' Hosting is suspended until '.AccountMoneyHolds::invoiceName($bill).' is paid.');
    }
    /** The bill for a lost payment, under its hold: its state and a link, as the customer's invoice names it. */
    private static function bill(int $id,string $key): Row
    {
        $invoice=Invoice::find($id);$line='The lost payment is billed again on '.AccountMoneyHolds::invoiceName($id).'.';
        if($invoice?->status==='pending'&&$invoice->due_at){$line.=' '.StaffTime::due($invoice->due_at,StaffTime::pastDue($invoice->due_at,app(Clock::class)->now())).'.';}
        $value=$invoice?Value::coded(InvoiceStatus::state((string)$invoice->status),Reader::Staff,$line)
            :Value::state(State::Deleted,Reader::Staff,$line);
        return Row::make('Bill',$value)->key('row-hold-bill-'.$key)->actions(Sheet::link('hold_bill_'.substr($key,0,12),'Open invoice',$invoice?Facts::invoiceUrl($id):null));
    }
    private static function open(int $customer): array
    { return AccountPageReads::get(__METHOD__,$customer,static fn()=>($owner=User::find($customer))?AccountMoneyHolds::open($owner):[]); }
    public static function customerHeld(int $customer): bool
    { try{return self::open($customer)!==[];}catch(\Throwable){return true;} }
    public static function actions(Domain $d): array { return self::customerActions((int)$d->user_id); }
    public static function customerActions(int $customer): array
    {
        try{StaffOperationReview::requirePermission(Auth::user(),'release',null);$holds=self::open($customer);}catch(\Exception){return [];}
        return array_map(function($hold)use($customer): Action {
            $key=AccountMoneyHolds::key($hold['dispute']);
            return Action::make('release_money_hold_'.$key)->label('Release hold')->requiresConfirmation()->modalHeading('Release hold')
                ->modalSubmitActionLabel('Release hold')->modalDescription(fn()=>self::releaseNote($customer,$hold))
                ->action(function()use($customer,$key):void {
                    try{AccountMoneyHolds::release(Auth::user(),$customer,$key);Notification::make()->success()->title('Hold released')->send();}
                    catch(\Throwable $error){Notification::make()->danger()->title("Couldn't release hold")->body(UnexpectedError::explain($error,'account hold release',$customer,'Reload the page and try again.'))->send();}
                });
        },$holds);
    }
}
