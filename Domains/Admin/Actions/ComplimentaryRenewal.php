<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Paymenter\Extensions\Servers\Domains\Renewal\PaymentClearanceFailure;
use Filament\Actions\Action;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormStale;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\{AccountPageReads, UnexpectedError};
/** A free renewal staff give one domain from its page: the terms on offer, and the guard against renewing it twice. */
final class ComplimentaryRenewal
{
    private static function complimentaryTerms(Domain $d): array
    {
        if(!Staff::can('admin.domains.manage')||!Staff::can('admin.domains.fund')||!Staff::can(Staff::COSTS)||$d->status!=='active'||$d->service?->status!=='active'){return [];}
        // A renewal row that cannot be read is unsettled as far as this offer goes.
        try{if(self::renewalUnsettled($d)){return [];}
            if(\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop::stopped(\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop::read($d))||($d->renewal_policy['automatic_spend_paused']??false)){return [];}
            return array_filter(app(\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::class)->complimentaryOptions((int)$d->id,Auth::user())['terms'],fn($t)=>$t['cost']!==null);
        }catch(\Exception){return [];}
    }
    /** A renewal of this domain is open or unconfirmed, or one already renewed the current expiry: a free one now could renew it twice at our cost. */
    public static function renewalUnsettled(Domain $d): bool
    {
        $expiry=$d->provider_expires_at?->format('Y-m-d');
        return $d->operations()->where('action','renew')->get(['id','state','base_expires_at'])->contains(fn($op)=>!in_array($op->state,\Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus::FINISHED,true)
            ||($op->state==='succeeded'&&$expiry!==null&&$op->base_expires_at?->format('Y-m-d')===$expiry));
    }
    public static function complimentaryRenewal(Domain $d): Action
    {
        return Action::make('complimentary_renewal')->label('Complimentary renewal')->color('gray')
            ->visible(fn()=>AccountPageReads::get(self::class.'.complimentary',(int)$d->id,fn()=>self::complimentaryTerms($d))!==[])
            ->modalHeading('Complimentary renewal')->modalSubmitActionLabel('Renew for '.MoneyDisplay::charge('0.00'))->modalWidth('3xl')->modalFooterActionsAlignment(\Filament\Support\Enums\Alignment::End)
            ->schema(function()use($d):array {
                try{$options=app(\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::class)->complimentaryOptions((int)$d->id,Auth::user());}catch(\Throwable){$options=['terms'=>[]];}
                $terms=self::complimentaryTerms($d);$company=\Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company();
                // The domain's linked service owns its displayed annual price, even when owner requests are closed.
                try{$service=$d->service;$annual=$service?->currency_code==='USD'?\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PriceCatalogue::retail((string)$service->price):null;}catch(\Throwable){$annual=null;}
                $term=fn(\Filament\Schemas\Components\Utilities\Get $get)=>$terms[(int)$get('years')]??null;
                $facts=static fn(array $rows)=>\Filament\Schemas\Components\Html::make(fn()=>view('domains::admin.renewal-facts',['facts'=>$rows]));
                return [\Filament\Forms\Components\Hidden::make('seen')->default(json_encode($terms)),$facts(['Domain'=>['value'=>$d->domain],'Expires'=>['value'=>StaffTime::day($d->provider_expires_at)??'Missing']]),
                    \Filament\Forms\Components\Select::make('years')->label('Years')->inlineLabel()->extraFieldWrapperAttributes(['class'=>'domains-renewal-years'])->helperText('Up to '.($options['max_years']??0).(($options['max_years']??0)===1?' year.':' years.'))->options(array_combine(array_keys($terms),array_map(fn($t)=>$t['years'].' '.($t['years']===1?'year':'years'),$terms)))->default(array_key_first($terms))->required()->live(),
                    \Filament\Schemas\Components\Html::make(fn(\Filament\Schemas\Components\Utilities\Get $get)=>view('domains::admin.renewal-facts',['facts'=>[
                        'New expiry'=>['value'=>isset($term($get)['expiry'])?StaffTime::day(\Carbon\CarbonImmutable::parse($term($get)['expiry'])):'Missing'],
                        'Total'=>['value'=>MoneyDisplay::charge('0.00'),'sub'=>isset($term($get)['cost'])?($company!==''?$company.' covers':'We cover').' the '.MoneyDisplay::exact((string)$term($get)['cost']).' registrar renewal cost.':'No current registrar renewal cost.'],
                        'Next annual renewal'=>['value'=>$annual===null?'Missing':MoneyDisplay::perYear(MoneyDisplay::charge($annual)),// One renewal is this dialog's; every renewal is the customer's setting, linked for staff who may change it.
                            'sub'=>new \Illuminate\Support\HtmlString((($url=$d->user?\Paymenter\Extensions\Servers\Domains\Admin\Support\ComplimentaryAccountSetting::url($d->user):null)?'<a class="fi-link domains-link" href="'.e($url).'">Complimentary domains for this customer</a>':''))],
                    ]]))];
            })->action(function(array $data)use($d):void {
                try {
                    // Staff approve the costs and dates the dialog opened with.
                    $terms=self::complimentaryTerms($d);$term=$terms[(int)($data['years']??0)]??null;
                    if(!$term||json_encode($terms)!==($data['seen']??null)){throw new OwnerFormStale;}
                    app(\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles::class)->complimentary((int)$d->id,Auth::user(),$term['years'],new \Paymenter\Extensions\Servers\Domains\Data\Money($term['cost'],'USD'),'staff_complimentary_renewal');
                    \Filament\Notifications\Notification::make()->success()->title('Renewal queued')->send();
                } catch(\Throwable $error){
                    $reason=match(true){
                        $error instanceof OwnerFormStale=>OwnerFormStale::AGAIN,
                        PaymentClearanceFailure::needsRepair($error)=>PaymentClearanceFailure::REPAIR,
                        default=>'Reload the domain and check its renewal terms and registrar cost.',
                    };
                    \Filament\Notifications\Notification::make()->danger()->title('Could not renew')->body(UnexpectedError::explain($error,'free renewal',$d->id,$reason))->send();
                }
            });
    }
}
