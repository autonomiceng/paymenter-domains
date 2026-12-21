<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Filament\Actions\Action;
use Filament\Forms\Components\{Checkbox,Hidden,Textarea};
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\{Auth,Log};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionPaymentReviews;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
/** Retained payment discrepancy and audited acknowledgement, with no financial disposition. */
final class AcquisitionPaymentReview
{
    public static function count(Domain $d): int
    {return AcquisitionPaymentReviews::count($d);}
    public static function actions(Domain $d): array
    {
        $actor=Auth::user();if(!$actor instanceof \App\Models\User||self::count($d)===0){return [];}
        try{$ticket=app(AcquisitionPaymentReviews::class)->ticket($actor,(int)$d->id);}catch(\Exception){return [];}
        return [Action::make('review_late_payment')->label('Record payment review')->color('warning')->modalWidth('lg')
            ->modalDescription('Saves your review and clears these payment alerts.')
            ->schema([Hidden::make('review_key')->default($ticket),
                Checkbox::make('confirmed')->label('I checked the invoice, payments and account credit')->accepted()->required(),
                Textarea::make('reason')->label('Reason')->required()->minLength(5)->maxLength(500)->rows(3)
                    ->rules(['regex:'.StaffReason::SINGLE_LINE])->validationMessages(['regex'=>'Use one line.'])])
            ->action(function(array $data,$livewire)use($d):void {
                try{
                    $actor=Auth::user();if(!$actor instanceof \App\Models\User){throw new \DomainException(StaffHoldingReview::STAFF_REQUIRED);}
                    app(AcquisitionPaymentReviews::class)->review($actor,(int)$d->id,(string)($data['review_key']??''),trim((string)($data['reason']??'')),($data['confirmed']??false)===true);
                    Notification::make()->success()->title('Payment review recorded')->send();
                    $livewire->redirect(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource::getUrl('view',['record'=>$d->id]));
                }catch(\Throwable $e){
                    Log::warning('Domains payment review refused.',['domain_id'=>$d->id,'exception_class'=>$e::class]);
                    Notification::make()->danger()->title("Couldn't record payment review")->body('Reload the page and try again.')->send();
                }finally{$livewire->mountedActions=[];}
            })];
    }
}
