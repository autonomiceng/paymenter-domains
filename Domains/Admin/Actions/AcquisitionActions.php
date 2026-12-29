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
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDecisions;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingNativeIdentity;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionRetirement, InvoiceBinding, UnpaidAcquisitionProof,
};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
final class AcquisitionActions
{
    public const DESCRIPTION='Closes the unpaid order and releases the domain name.';
    /** Service refusals => the dialog's failure line. Unknown refusals get the generic line. */
    private const FAILURES=[
        PaymentClearanceFailure::REPAIR=>PaymentClearanceFailure::REPAIR,
        StaffHoldingReview::STAFF_REQUIRED=>"You don't have permission to cancel orders.",
        MoneyDecisions::BUSY=>MoneyDecisions::BUSY,
        AcquisitionRetirement::REASON_REQUIRED=>'Enter a reason.',
        AcquisitionRetirement::ORDER_CHANGED=>'Review the order again before cancelling.',
        HoldingNativeIdentity::AUTHORITY_CHANGED=>'This order changed. Reload the page and try again.',
        HoldingNativeIdentity::MARKERS_CHANGED=>'This order changed. Reload the page and try again.',
        InvoiceBinding::CHECKOUT_CHANGED=>'This order changed. Reload the page and try again.',
        InvoiceBinding::BINDING_CHANGED=>'This order changed. Reload the page and try again.',
        AcquisitionRetirement::INVOICE_OPEN=>"Can't cancel: the invoice is still open. Cancel the invoice first.",
        AcquisitionRetirement::SHARED_INVOICE=>"Can't cancel: the invoice has other items. Cancel it in Paymenter.",
        UnpaidAcquisitionProof::NOT_RETIRABLE=>"Can't cancel: the order is no longer pending, or it has other requests or registrar details.",
        UnpaidAcquisitionProof::PAYMENT_SEEN=>"Can't cancel: this order has a payment or a payment attempt.",
        UnpaidAcquisitionProof::MAY_HAVE_STARTED=>"Can't cancel: a registrar request may have started.",
        UnpaidAcquisitionProof::UNPROVEN=>"Can't cancel: couldn't confirm the order is unpaid.",
    ];
    public static function make(Domain $d): array
    {
        if(!Staff::can('admin.domains.manage')||!Staff::can(AcquisitionRetirement::PERMISSION)
            ||!in_array($d->status,Domain::PENDING,true)){return [];}
        // A paid order goes through Cancel and refund on its request.
        try{$l=HoldingLocks::take($d,advisory:true);$stamp=StaffHoldingReview::stamp($l);if(UnpaidAcquisitionProof::paid($l)){return [];}}catch(\Exception){return [];}
        return [Action::make('retire_unpaid')->label('Cancel order')->color('danger')->requiresConfirmation()
            ->modalHeading('Cancel order?')->modalDescription(self::DESCRIPTION)->modalSubmitActionLabel('Cancel order')->modalWidth('lg')
            ->schema([Hidden::make('review_key')->default(fn()=>StaffHoldingReview::ticket((int)Auth::id(),(int)$d->id,'retire_unpaid',$stamp,app(Clock::class))),
                Textarea::make('reason')->label('Reason')->required()->minLength(5)->maxLength(500)->rows(3)
                    ->rules(['regex:'.StaffReason::SINGLE_LINE])->validationMessages(['regex'=>'Use one line.'])])
            ->action(function(array $data,$livewire)use($d):void {
                try{
                    $actor=Auth::user();if(!$actor instanceof \App\Models\User){throw new \DomainException(StaffHoldingReview::STAFF_REQUIRED);}
                    app(AcquisitionRetirement::class)->retire((int)$d->id,$actor,(string)($data['review_key']??''),trim((string)($data['reason']??'')));
                    Notification::make()->success()->title('Order cancelled')->send();
                    $livewire->redirect(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource::getUrl('view',['record'=>$d->id]));
                }catch(\Throwable $e){
                    $message=$e instanceof \DomainException?(self::FAILURES[$e->getMessage()]??null):null;
                    Log::warning('Domains unpaid retirement refused.',['domain_id'=>$d->id,'exception_class'=>$e::class]);
                    Notification::make()->danger()->title("Couldn't cancel order")->body($message??'Reload the page and try again.')->send();
                }finally{$livewire->mountedActions=[];}
            })];
    }
}
