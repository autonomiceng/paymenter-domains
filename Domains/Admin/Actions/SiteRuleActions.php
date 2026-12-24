<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Filament\Actions\Action;
use Filament\Forms\Components\{Hidden, TagsInput, TextInput};
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Admin\Support\FieldRules;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Storefront\{Search\SuggestedEndings, Storefront};
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** The forms of Domains > Settings. Each saves one rule for every registrar account, and a page that showed an older value is refused. */
final class SiteRuleActions
{
    /** Shown once in a form whose rule covers every registrar account. */
    public static function scope(): TextEntry
    { return TextEntry::make('applies_to')->label('Applies to')->state('All registrar accounts'); }
    public static function orderReview(): Action
    {
        return self::form('new_account_limits',[self::scope(),
            TextInput::make('limit')->label('Review orders over (USD)')->numeric()->minValue(0.01)->required()
                ->default(fn()=>($saved=NewAccountLimits::read())===null?null:PricingRule::decimal($saved['limit_minor'])),
            self::number('age_days','Payment age (days)',1,36500,fn()=>NewAccountLimits::read()['age_days']??null)
                ->helperText('Skip review if the customer has a payment older than this.')],
            static function(Review $review,array $data):void {
                $minor=PricingRule::minor((string)$data['limit']);$days=(int)$data['age_days'];
                $review->input(['age_days'=>$days,'limit_minor'=>$minor]);
                $review->local(fn()=>NewAccountLimits::saveLocked($days,$minor));
            });
    }
    /** One list for the whole store, in the order a search checks it. Display only, so it keeps no history and asks no reason. */
    public static function searchSuggestions(): Action
    {
        return Action::make('suggested_endings')->modalHeading('Edit search suggestions')->modalSubmitActionLabel('Save')->modalWidth('lg')
            ->visible(fn()=>self::can('acceptance'))
            ->schema([TagsInput::make('endings')->label('TLDs in search order')->reorderable()->placeholder('.net')
                ->default(fn()=>array_map(static fn(string $ending)=>'.'.$ending,SuggestedEndings::saved()))
                ->suggestions(fn()=>array_map(static fn(array $row)=>'.'.$row['tld'],array_filter(rescue(fn()=>app(Storefront::class)->endings(),[],false),static fn(array $row)=>$row['terms']!==[])))])
            ->action(static function(array $data,Action $action):void {
                abort_unless(self::can('acceptance'),403);
                try{SuggestedEndings::save($data['endings']??[]);}
                catch(\InvalidArgumentException $error){Notification::make()->danger()->title("Couldn't save")->body($error->getMessage())->send();$action->halt();}
                Notification::make()->success()->title('Saved')->send();
            });
    }
    /** @param \Closure(Review,array):void $write */
    private static function form(string $name,array $fields,\Closure $write): Action
    {
        return Action::make($name)->visible(fn()=>self::can($name))->modalHeading(Review::ACTIONS[$name])->modalSubmitActionLabel('Save')->modalWidth('lg')
            ->schema([self::ticket($name),...$fields,FieldRules::reason()])
            ->action(static fn(array $data)=>self::save($name,$data,$write));
    }
    private static function save(string $name,array $data,\Closure $write): void
    {
        try{
            $review=new Review((int)Auth::id(),Review::ALL_ACCOUNTS,null,$name,(string)($data['review_key']??''),trim((string)($data['reason']??'')));
            $write($review,$data);Notification::make()->success()->title('Saved')->send();
        }catch(\Throwable $error){
            UnexpectedError::log($error,$name.' setting');SettingsActions::refused($error,$name,$data,Review::ALL_ACCOUNTS,null)->send();
        }
    }
    private static function can(string $name): bool
    { return Staff::can(Staff::POLICY)&&collect(Review::rights($name))->every(static fn(string $right)=>Staff::can($right)); }
    private static function ticket(string $name): Hidden
    { return Hidden::make('review_key')->default(fn()=>Review::ticket((int)Auth::id(),Review::ALL_ACCOUNTS,null,$name,(string)Review::ruleStamp($name))); }
    private static function number(string $field,string $label,int $min,int $max,\Closure $saved): TextInput
    { return TextInput::make($field)->label($label)->integer()->minValue($min)->maxValue($max)->required()->default($saved); }
}
