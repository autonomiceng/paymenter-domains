<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Filament\Actions\Action;
use Filament\Forms\Components\{Hidden, TagsInput, TextInput};
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\{Html, Text};
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Admin\Support\FieldRules;
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueFreshness;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{NewAccountLimits, UnpaidHoldSetting};
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchedules;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{SiteRules, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\SuggestedEndings;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** The forms and switches of Domains > Settings. Each saves one rule for every registrar account, and a page that showed an older value is refused. */
final class SiteRuleActions
{
    /** Shown once in a form whose rule covers every registrar account. */
    public static function scope(): TextEntry
    { return TextEntry::make('applies_to')->label('Applies to')->state('All registrar accounts'); }
    public static function privacy(string $key,string $name): Action
    {
        return self::form('registrar_privacy',[\Filament\Forms\Components\Radio::make('privacy')->label('Eligible '.$name.' domains')
            ->options(SiteRules::PRIVACY)->required()->default(fn()=>SiteRules::privacy($key))],registrar:$key);
    }
    public static function priceAge(): Action
    {
        return self::form('price_freshness',[self::scope(),self::number('hours','Maximum age of synced prices (hours)',CatalogueFreshness::MIN,CatalogueFreshness::MAX,fn()=>SiteRules::read('price_freshness'))
            ->helperText('Block new orders that use older prices.')]);
    }
    public static function unpaidOrders(): Action
    {
        [$min,$max]=[UnpaidHoldSetting::MIN,UnpaidHoldSetting::MAX];
        return self::form('unpaid_hold',[self::scope(),self::number('minutes','Close after (minutes)',$min,$max,fn()=>SiteRules::read('unpaid_hold'))
            ->helperText($min.' to '.number_format($max).' minutes. Default '.UnpaidHoldSetting::DEFAULT.'.')],'This also applies to open unpaid orders.');
    }
    public static function renewalInvoices(): Action
    {
        $saved=fn(string $day)=>SiteRules::read('renewal_billing')[$day]??null;
        return self::form('renewal_billing',[self::scope(),
            self::number('issue_days','Issue (days before expiry)',BillingCalendar::MIN_DUE+1,BillingCalendar::MAX_ISSUE,fn()=>$saved('issue'))->live(debounce:350)
                ->helperText('Before the due date, up to '.BillingCalendar::MAX_ISSUE.' days before expiry. Default '.BillingCalendar::DEFAULT_ISSUE.'.')
                ->rule(fn(Get $get)=>FieldRules::rule(static function(mixed $value,\Closure $fail)use($get):void {
                    $due=filter_var($get('due_days'),FILTER_VALIDATE_INT);
                    if($due!==false&&filter_var($value,FILTER_VALIDATE_INT)!==false&&(int)$value<=$due){$fail('Must be more than the due days ('.$due.').');}
                })),
            self::number('due_days','Due (days before expiry)',BillingCalendar::MIN_DUE,BillingCalendar::MAX_ISSUE-1,fn()=>$saved('due'))->live(debounce:350)
                ->helperText('At least '.BillingCalendar::MIN_DUE.' days before expiry. Default '.BillingCalendar::DEFAULT_DUE.'.'),
            Html::make(function(Get $get) {
                $preview=config('domains.renewal_preview');
                return is_callable($preview) ? $preview((int)$get('issue_days'),(int)$get('due_days')) : null;
            })->key('renewal_preview')],'Invoices already issued keep their dates.');
    }
    public static function reminders(): Action
    {
        $days=fn(string $side,string $label)=>TextInput::make($side)->label($label)->required()->maxLength(80)->rule(self::days())
            ->default(fn()=>($saved=ReminderSchedules::read())===null?null:implode(', ',$side==='before'?array_reverse($saved[$side]):$saved[$side]));
        return self::form('reminders',[self::scope(),$days('before','Days before expiry'),$days('after','Days after expiry'),
            Text::make('Separate days with commas. Use 0 for expiry day. Maximum 365.')->key('days_help')],
            fn()=>SiteRules::on('reminders')?null:'Reminder emails will stay off.')->modalHeading('Edit schedule');
    }
    public static function orderReview(): Action
    {
        return self::form('new_account_limits',[self::scope(),
            TextInput::make('limit')->label('Hold paid orders over (USD)')->numeric()->minValue(0.01)->required()
                ->default(fn()=>($saved=NewAccountLimits::read())===null?null:PricingRule::decimal($saved['limit_minor'])),
            self::number('age_days','Payment age (days)',1,36500,fn()=>NewAccountLimits::read()['age_days']??null)
                ->helperText('Skip review if the customer has a qualifying payment older than this.')],null,
            static function(Review $review,array $data):void {
                $minor=PricingRule::minor((string)$data['limit']);$days=(int)$data['age_days'];
                $review->input(['age_days'=>$days,'limit_minor'=>$minor]);
                $review->local(fn()=>NewAccountLimits::saveLocked($days,$minor));
            });
    }
    /** One list for the whole store, in the order a search checks it. Display only, so it keeps no history and asks no reason. */
    public static function searchSuggestions(): Action
    {
        return Action::make('suggested_endings')->modalHeading('Edit suggested TLDs')->modalSubmitActionLabel('Save')->modalWidth('lg')
            ->visible(fn()=>self::can('acceptance'))
            ->schema([TagsInput::make('endings')->label('TLDs in search order')->reorderable()
                ->default(fn()=>array_map(static fn(string $ending)=>'.'.$ending,SuggestedEndings::saved()))
                ->suggestions(fn()=>array_map(static fn(string $ending)=>'.'.$ending,SuggestedEndings::onSale()))])
            ->action(static function(array $data,Action $action):void {
                abort_unless(self::can('acceptance'),403);
                try{SuggestedEndings::save($data['endings']??[]);}
                catch(\InvalidArgumentException $error){Notification::make()->danger()->title("Couldn't save")->body($error->getMessage())->send();$action->halt();}
                Notification::make()->success()->title('Saved')->send();
            });
    }
    /** Each switch asks first, both ways. */
    public static function toggle(string $rule,string $lateWarning = ''): Action
    {
        $turn=fn()=>SiteRules::on($rule)?'Turn off':'Turn on';
        $description=fn()=>match($rule){
            'reminders'=>null,
            'early_renewal'=>SiteRules::on($rule)?'Customers can no longer pay before the scheduled renewal invoice.':'Customers can pay before the scheduled renewal invoice.',
            'late_renewal'=>SiteRules::on($rule)?'If a paid late renewal is still unsent at its deadline, we return the payment.':($lateWarning?:null)};
        // A plain form keeps the heading alone when there is no description.
        return Action::make($rule.'_switch')->visible(fn()=>self::can($rule))->requiresConfirmation(fn()=>$description()!==null)->modalWidth('lg')->modalSubmitActionLabel($turn)
            ->modalHeading(fn()=>$turn().' '.match($rule){'reminders'=>'expiry reminder emails for all registrars','early_renewal'=>'early renewal for all registrars','late_renewal'=>'late renewal'}.'?')->modalDescription($description)
            ->schema([self::ticket($rule),SettingsActions::direction(fn()=>SiteRules::on($rule))])
            ->action(static function(array $data)use($rule):void {
                // The dialog does what it said when it opened. A rule that already stands there is left alone.
                $on=($data['on']??null)===true;
                if(SiteRules::on($rule)!==$on){self::save($rule,[...$data,'on'=>$on,'reason'=>$on?'Turned on':'Turned off']);}
            });
    }
    /** @param ?\Closure(Review,array):void $write a writer of its own; the site rules share theirs */
    private static function form(string $name,array $fields,string|\Closure|null $note=null,?\Closure $write=null,?string $registrar=null): Action
    {
        $action=$registrar===null?$name:$registrar.'_privacy';
        return Action::make($action)->visible(fn()=>self::can($name))->modalHeading(Review::ACTIONS[$name])->modalDescription($note)->modalSubmitActionLabel('Save')->modalWidth('lg')
            ->schema([self::ticket($name),...$fields,...(in_array($name,Review::NO_REASON,true)?[]:[FieldRules::reason()])])
            ->action(static fn(array $data)=>self::save($name,$registrar===null?$data:['registrar'=>$registrar]+$data,$write));
    }
    private static function save(string $name,array $data,?\Closure $write=null): void
    {
        try{
            $review=new Review((int)Auth::id(),Review::ALL_ACCOUNTS,null,$name,(string)($data['review_key']??''),trim((string)($data['reason']??'')));
            $summary=$write===null?app(StaffSettingsWrites::class)->run($review,$data):$write($review,$data);
            $body=SettingsActions::republished($summary);
            Notification::make()->status($body===null?'success':'warning')->title('Saved')->body($body)->send();
        }catch(\Throwable $error){
            UnexpectedError::log($error,$name.' setting');SettingsRefusals::refused($error,$name,$data,Review::ALL_ACCOUNTS,null)->send();
        }
    }
    private static function can(string $name): bool
    { return Staff::can(Staff::POLICY)&&collect(Review::rights($name))->every(static fn(string $right)=>Staff::can($right)); }
    private static function ticket(string $name): Hidden
    { return Hidden::make('review_key')->default(fn()=>Review::ticket((int)Auth::id(),Review::ALL_ACCOUNTS,null,$name,(string)Review::ruleStamp($name))); }
    private static function number(string $field,string $label,int $min,int $max,\Closure $saved): TextInput
    { return TextInput::make($field)->label($label)->integer()->minValue($min)->maxValue($max)->required()->default($saved); }
    /** Names the first day the save would refuse, under the field. */
    private static function days(): ValidationRule
    {
        return FieldRules::rule(static function(mixed $value,\Closure $fail):void {
            foreach(preg_split('/[\s,]+/',trim((string)$value),-1,PREG_SPLIT_NO_EMPTY)?:[] as $part){
                if(!ctype_digit($part)||(int)$part>365){$fail('"'.mb_strimwidth($part,0,20,'...').'" is not a day from 0 to 365.');return;}
            }
        });
    }
}
