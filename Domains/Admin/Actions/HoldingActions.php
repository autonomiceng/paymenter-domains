<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Paymenter\Extensions\Servers\Domains\Renewal\PaymentClearanceFailure;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Filament\Actions\Action;
use Filament\Forms\Components\{Hidden,Textarea};
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\{Auth,Log};
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Facts;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingNativeIdentity;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{RenewalCycles,RenewalRedemption,RenewalStop};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
/** Owned holding actions only; native service controls remain upstream. */
final class HoldingActions
{
    /** Default actions while Auto-renew is on or staff have stopped it. */
    public const LABELS=['stop'=>'Turn off','resume'=>'Turn on'];
    private const DONE=['stop'=>'Auto-renew turned off','resume'=>'Auto-renew turned on','restored'=>'Restore confirmed'];
    private const CHANGED='This domain changed. Reload the page and try again.';
    /** Service refusals => the dialog's failure line. Unknown refusals get the generic line. */
    private const FAILURES=[
        PaymentClearanceFailure::REPAIR=>PaymentClearanceFailure::REPAIR,
        StaffSettingsReview::STAFF_REQUIRED=>"You don't have permission to change renewals.",
        StaffHoldingReview::STAFF_REQUIRED=>"You don't have permission to change renewals.",
        StaffReason::REQUIRED=>'Enter a reason (5 to 500 characters).',
        StaffHoldingReview::CHANGED=>self::CHANGED,
        StaffSettingsReview::KEY_USED=>self::CHANGED,HoldingNativeIdentity::AUTHORITY_CHANGED=>self::CHANGED,
        StaffHoldingReview::HISTORY_FULL=>'History for this domain is full. Ask your site admin.',
        RenewalCycles::OFF_REFUSED=>'We couldn’t cancel the renewal invoice. Check its payments and try again.',
        StaffHoldingReview::RESUME_UNPROVEN=>"The service isn't active, the registration isn't confirmed yet, or the service has an immediate cancellation. Check the service, then try again.",
        StaffHoldingReview::RESTORE_OWED=>'A renewal is still open. Resolve the renewal request or invoice, then try again.',
        StaffHoldingReview::RESTORE_UNREAD=>'We couldn’t verify the expiry date with the registrar. Select Sync now and try again.',
    ];
    public static function make(Domain $d): array
    {
        if(!Staff::can('admin.domains.manage')){return [];}
        try{$l=HoldingLocks::page($d);$stamp=StaffHoldingReview::stamp($l);$stopped=RenewalStop::blocked($l);
            $renewal=$l['operations']->first(fn($op)=>RenewalCycles::offEffect($op,$l)!==null);$effect=RenewalCycles::offEffect($renewal,$l);}catch(\Exception){return [];}
        try{$restored=StaffHoldingReview::restorable($l,app(Clock::class)->now());}catch(\Exception){$restored=null;}
        $out=[];
        foreach(StaffHoldingReview::ACTIONS as$name=>$unused){
            $block=$name==='stop'&&!$stopped&&RenewalStop::ownerOff($l);
            $label=$block?'Block renewals':(self::LABELS[$name]??StaffHoldingReview::ACTIONS[$name]);
            $confirm=$block||$name==='restored'?$label:$label.' auto-renew';$partial=$name==='stop'&&$effect==='partial';
            $out[]=Action::make($name)->label($label)->color('gray')->modalSubmitAction(fn(Action $action)=>$partial?false:($name==='stop'?$action->color('danger'):$action))
                ->visible(fn()=>Staff::can(StaffHoldingReview::permission($name))&&match(true){$name==='restored'=>$restored!==null,
                    // Only a restore is possible in redemption, as on the customer's page.
                    RenewalRedemption::current($d)=>false,$name==='stop'=>!$stopped&&DomainDecisions::registered($d),default=>$stopped})
                ->requiresConfirmation()->modalHeading($name==='restored'?'Was this domain restored at the registrar?':$confirm.'?')->modalSubmitActionLabel($confirm)->modalCancelActionLabel($partial?'Close':null)
                ->modalDescription(self::description($name,$effect,$renewal?->invoice_id,$restored))->modalWidth('lg')
                ->schema($partial?[]:[Hidden::make('review_key')->default(fn()=>StaffHoldingReview::ticket((int)Auth::id(),(int)$d->id,$name,$stamp,app(Clock::class))),
                    // The history keeps who confirmed a restore, when and both dates. A reason would only repeat them.
                    ...($name==='restored'?[]:[Textarea::make('reason')->label('Reason')->required()->minLength(5)->maxLength(500)->rows(3)
                        ->rules(['regex:'.StaffReason::SINGLE_LINE])->validationMessages(['regex'=>'Use one line.'])])])
                ->action(function(array $data,$livewire)use($d,$name,$block):void {
                    try{
                        $actor=Auth::user();if(!$actor instanceof \App\Models\User){throw new \DomainException(StaffSettingsReview::STAFF_REQUIRED);}
                        app(StaffHoldingReview::class)->run($actor,(int)$d->id,$name,(string)($data['review_key']??''),trim((string)($data['reason']??'')));
                        Notification::make()->success()->title($block?'Renewals blocked':self::DONE[$name])->send();
                        $livewire->redirect(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource::getUrl('view',['record'=>$d->id]));
                    }catch(\Throwable $error){
                        $message=$error instanceof \DomainException?(self::FAILURES[$error->getMessage()]??null):null;
                        if($message===null){Log::warning('Domains holding change failed.',['domain_id'=>$d->id,'action'=>$name,'exception_class'=>$error::class]);
                            $message='Reload the page and try again.';}
                        Notification::make()->danger()->title("Couldn't update renewal")->body($message)->send();
                    }finally{$livewire->mountedActions=[];}
                });
        }
        return $out;
    }
    /** What the confirm says: the facts of the customer's dialog (RenewalPayment::offRisk) in staff words. A staff stop also takes the customer's own renewal and switch away, whether Auto-renew is on or already off. */
    private static function description(string $action,?string $effect,?int $invoice,?string $restored): string|HtmlString
    {
        if($action==='resume'){return 'Restarts renewal invoices and removes any pending service cancellation.';}
        if($action==='restored'){return 'This updates the expiry date to '.StaffTime::day($restored).' for reminders and renewal invoices.';}
        $name=$invoice===null?'':Facts::invoiceName($invoice);
        if($effect==='partial'){
            $url=Facts::invoiceUrl($invoice);
            return new HtmlString(($url?'<a class="fi-link domains-link" href="'.e($url).'">'.e($name).'</a>':e($name)).' is partly paid. Cancel the invoice first to return the payment to the customer.');
        }
        return 'The customer won’t be able to renew manually or turn Auto-renew back on.'.match($effect){
            'cancel'=>' We’ll cancel '.$name.'.',
            'keep'=>' Payment for '.$name.' is processing. If it goes through, the domain renews. If it fails, we’ll cancel the invoice.',
            default=>'',
        };
    }
}
