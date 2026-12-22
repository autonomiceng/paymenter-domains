<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Filament\Actions\Action;
use Filament\Forms\Components\{Hidden,Textarea,TextInput};
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Admin\Support\FieldRules;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{PricingRules,RestoreCost};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;

/** Uses the call limits row's permission, review ticket, audit and Filament form, and only for staff who can see costs. */
final class RestoreCostAction
{
    public const LABEL = 'Restore cost';
    public static function make(Account $account,string $stamp): Action
    {
        $server=(int)$account->server_id; ['default'=>$default,'includes_year'=>$year]=Offers::restore($account->registrar_key);
        return Action::make('restore_cost_'.$server)->label('Edit')->color('gray')
            ->visible(fn()=>Staff::can(Staff::POLICY)&&Staff::can(Staff::COSTS)&&Staff::can(Review::permission('restore_cost')))
            ->modalHeading('Edit restore cost')->modalDescription('Enter the registrar’s cost '.($year?'including a one-year renewal.':'excluding renewal.'))->modalSubmitActionLabel('Save')
            ->schema([Hidden::make('review_key')->default(fn()=>Review::ticket((int)Auth::id(),$server,null,'restore_cost',$stamp)),
                TextInput::make('cost')->label('Restore cost (USD)')->inputMode('decimal')->placeholder($default)->maxLength(8)->live(debounce:500)
                    ->default(fn()=>RestoreCost::read($server))
                    ->rule(FieldRules::check(static fn($state)=>RestoreCost::validate($state,$default)))
                    ->helperText(static function($state)use($default,$year):?string {
                        try{return self::effect(RestoreCost::validate($state,$default)??$default,$year);}catch(\DomainException){return null;}
                    }),
                Textarea::make('reason')->label('Reason')->required()->minLength(5)->maxLength(500)->rows(2)->rules(['regex:'.StaffReason::SINGLE_LINE])->validationMessages(['regex'=>'Use one line.'])->helperText('Do not include credentials.')])
            ->action(static function(array $data)use($server):void {
                try{
                    $r=new Review((int)Auth::id(),$server,null,'restore_cost',(string)($data['review_key']??''),trim((string)($data['reason']??'')));
                    app(StaffSettingsWrites::class)->run($r,$data);
                    Notification::make()->success()->title('Restore cost saved')->send();
                }catch(\Throwable $e){Notification::make()->danger()->title("Couldn't save the restore cost")->body(UnexpectedError::explain($e,'restore cost save',$server))->send();}
            });
    }
    /** What customers see on the price list for this cost. */
    private static function effect(string $cost, bool $year): string
    {
        try{$fee=RestoreCost::fee($cost,(new PricingRules)->markupRule());}catch(\DomainException|\InvalidArgumentException){$fee=null;}
        return $fee===null?"Couldn't calculate the restore fee. Check Default pricing.":'For TLDs without their own restore cost, customers pay '.MoneyDisplay::charge($fee).($year?' in total.':' plus a one-year renewal.');
    }
}
