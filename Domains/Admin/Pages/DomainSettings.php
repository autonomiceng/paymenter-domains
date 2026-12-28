<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Pages;
use App\Admin\Pages\Settings;
use Filament\Actions\Action;
use Filament\Forms\Components\{Radio,TextInput};
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{SettingsActions,SiteRuleActions};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{DefaultNameservers,Sheet,StaffTabs};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Row,SettingsRow,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{SettingsPage,Section};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee,PricingRule,PricingRules};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\SettingsCatalogue;
use Paymenter\Extensions\Servers\Domains\Dns\{DnsResolverSettings,DohEndpoint};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsTemplateWrites,SiteDnsDefault};
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Plain,Reader,State};
use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderDelivery;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\SuggestedEndings;
/** Domains > Settings, its Shared rules tab and the menu item: every rule that holds for all registrar accounts, once. */
class DomainSettings extends SettingsPage
{
    /** Rows a sentence elsewhere links to. */
    public const PRICING='row-default-pricing';
    public const NAMESERVERS='row-default-nameservers';
    protected static string|\BackedEnum|null $navigationIcon='heroicon-o-cog-6-tooth';
    protected static string|\UnitEnum|null $navigationGroup='Domains';
    protected static ?string $navigationLabel='Settings';
    protected static ?\Filament\Pages\Enums\SubNavigationPosition $subNavigationPosition=\Filament\Pages\Enums\SubNavigationPosition::Top;
    protected static ?int $navigationSort=3;
    protected static ?string $slug='domain-settings';
    /** The row a link came for. */
    #[Locked] public ?string $row=null;
    public static function canAccess(): bool{return Staff::can();}
    public function mount(): void{Staff::requireView();$row=request()->query('row');$this->row=is_string($row)?$row:null;}
    /** The page at one of its rows, or null for staff who can't open it. */
    public static function at(string $row): ?string
    { return self::canAccess()?self::getUrl(['row'=>$row]).'#'.$row:null; }
    /** The menu item stays marked on every Settings tab and on a registrar account. */
    public static function getNavigationItemActiveRoutePattern(): string|array
    { return [static::getRouteName(),RegistrarSetup::getRouteName(),RegistrarAccount::getRouteName(),RegistrarHistory::getRouteName(),RegistrarBalances::getRouteName(),RoutingProfileResource::getRouteBaseName().'.*']; }
    public function getSubNavigation(): array{return StaffTabs::settings('Shared rules');}
    protected function head(): Head { return Head::make(StaffTabs::SETTINGS,Reader::Staff); }
    protected function actions(): array { return []; }
    /** A saved row redraws with its new value. */
    protected function afterActionCalled(Action $action): void{unset($this->cachedSchemas['content']);}
    protected function sections(): array
    {
        Staff::requireView();
        return [
            Section::make('Prices',[$this->defaultPricing(),
                self::rule('price_freshness',SiteRuleActions::priceAge())->help('Prices sync daily.')]),
            Section::make('New orders',[
                SettingsRow::make('Suggested TLDs',($endings=Fact::names(array_map(static fn(string $ending)=>'.'.$ending,SuggestedEndings::saved())))===null?Value::plain(Plain::None):Value::fact($endings))
                    ->actions(Sheet::edit(SiteRuleActions::searchSuggestions(),'Suggested TLDs'))->help('Search checks the requested name first, then TLDs for sale in this order. This list doesn’t change which TLDs are for sale.'),
                self::orderReview(),
                self::rule('unpaid_hold',SiteRuleActions::unpaidOrders(),'Orders stay open while payment is in progress.')->help('Changing the time affects open orders too. Closing an order frees the name for another customer.')]),
            ...(($privacy=self::privacyRows())?[Section::make('WHOIS privacy',$privacy)]:[]),
            Section::make('Renewals',[
                self::rule('renewal_billing',SiteRuleActions::renewalInvoices())->help('Invoices already issued keep their dates.'),
                self::reminders(),
                SettingsRow::toggle('Early renewal',$early=SiteRules::on('early_renewal'),SiteRuleActions::toggle('early_renewal'),$early?'Customers can pay before the scheduled renewal invoice.':null)->help('The registrar account must be able to send renewals.'),
                self::lateRenewal()]),
            Section::make('DNS',$this->dns()),
        ];
    }
    /** One row per connected registrar, each saying why its privacy can or can't be included. */
    private static function privacyRows(): array
    {
        $rows=[];
        foreach (RegistrarRegistry::connected() as $key=>$profile) {
            $row=SettingsRow::make($profile->name,Value::fact(Fact::words(SiteRules::PRIVACY[SiteRules::privacy($key)])))->help(match($profile->privacy){
                PrivacyMode::Free=>'Choose whether to include free privacy on new registrations and transfers across all '.$profile->name.' accounts.',
                PrivacyMode::Paid=>$profile->name.' charges for privacy. This store only offers free privacy.',default=>''});
            if ($profile->privacy===PrivacyMode::Free) { $row->actions(Sheet::edit(SiteRuleActions::privacy($key,$profile->name),$profile->name.' WHOIS privacy')); }
            $rows[]=$row;
        }
        return $rows;
    }
    /** One rule's saved value with its form. */
    private static function rule(string $rule,Action $edit,?string $sub=null): SettingsRow
    {
        $value=SiteRules::describe($rule,SiteRules::read($rule));$label=SiteRules::LABELS[$rule];
        return SettingsRow::make($label,$value===null?Value::state(State::CouldntRead,Reader::Staff,'Edit it to save a new value.'):Value::fact(Fact::words($value),$sub))->actions(Sheet::edit($edit,$label));
    }
    private function defaultPricing(): SettingsRow
    {
        try{$value=Value::fact(Fact::words(PricingRule::describe((new PricingRules)->defaultRule(),true)),SettingsActions::usedBy(SettingsCatalogue::followers()).' Estimated card fee is '.CardFee::describe(CardFee::read()).' per payment.');}
        catch(\DomainException|\InvalidArgumentException){$value=Value::state(State::CouldntRead,Reader::Staff,'Edit it to save a new value.');}
        return SettingsRow::make('Default pricing',$value)->help('Some custom markups include the card fee.')->actions(Sheet::edit(SettingsActions::defaultPricing(),'Default pricing'))->target($this->row===self::PRICING);
    }
    private static function orderReview(): SettingsRow
    {
        $limits=NewAccountLimits::read();
        return SettingsRow::make('Staff review',$limits===null?Value::state(State::CouldntRead,Reader::Staff,'Staff review every order until you save a new value.')
            :Value::fact(Fact::words('Hold paid orders over '.MoneyDisplay::charge(PricingRule::decimal($limits['limit_minor']))),'Skip review if the customer has a qualifying payment older than '.$limits['age_days'].' '.($limits['age_days']===1?'day':'days').'.'))
            ->actions(Sheet::edit(SiteRuleActions::orderReview(),'Staff review'))->help('Count registrations and transfers together per order. Account credit, refunded payments and disputed invoices don’t qualify.');
    }
    /** The saved days stay in view while the emails are off. */
    private static function reminders(): SettingsRow
    {
        $saved=SiteRules::read('reminders');$label=SiteRules::LABELS['reminders'];$on=$saved['enabled']??false;
        $edit=Sheet::edit(SiteRuleActions::reminders(),'schedule for '.lcfirst($label))->label('Edit schedule');
        $sub=($on?'':'Saved schedule: ').SiteRules::describe('reminders',$saved);
        $row=$saved===null?SettingsRow::make($label,Value::state(State::CouldntRead,Reader::Staff,'No reminders go out until you save new days.'))->actions($edit)
            :SettingsRow::toggle($label,$on,SiteRuleActions::toggle('reminders'),$sub)->also($edit);
        if($on&&ReminderDelivery::mailOff()){$row->warning('Reminders can’t go out. Check','Settings → Mail',Settings::canAccess()?Settings::getUrl(['tab'=>'mail::data::tab']):null);}
        return $row->help('We skip reminders while payment is in progress.');
    }
    private static function lateRenewal(): SettingsRow
    {
        $profiles=RegistrarRegistry::lateRenewals();
        $names=array_map(static fn($p)=>$p->name.($p->lateEndings===null?'':' .'.implode(', .',$p->lateEndings)).' domains',$profiles);
        $warning=implode(' ',array_filter(array_column($profiles,'lateWarning')));
        return SettingsRow::toggle('Late renewal',SiteRules::on('late_renewal'),SiteRuleActions::toggle('late_renewal',$warning),
            $names?'Eligible '.implode(' and eligible ',$names).' only.':null)
            ->help('The registrar must confirm eligibility. Redemption needs support.');
    }
    /** @return list<Row> The resolver only for staff who may see DNS settings. */
    private function dns(): array
    {
        $default=SiteDnsDefault::profile();$canEdit=Staff::canEditDefaultDns();
        $problem=SiteDnsDefault::refusal($canEdit)??($default?null:($canEdit?SiteDnsDefault::MISSING:SiteDnsDefault::ASK));
        $value=match(true){$problem===null=>Value::fact(Fact::names([$default->name]),DefaultNameservers::summary((array)$default->nameservers)),
            $default!==null=>Value::state(State::NeedsReview,Reader::Staff,$default->name.'. '.$problem),default=>Value::state(State::NotSet,Reader::Staff,$problem)};
        $rows=[SettingsRow::make('Default nameservers',$value)->help('New domains with hosting use this template. Others use their registrar’s nameservers. Customer choices take priority.')->actions(DefaultNameservers::choose())->target($this->row===self::NAMESERVERS)];
        if(!Staff::can(DnsTemplateWrites::VIEW)){return $rows;}
        [$endpoint,$reason,$forced]=app(DnsResolverSettings::class)->configuration();
        // No saved resolver is a choice, not a fault: checks use the server's resolver. Only unreadable settings warn.
        $resolver=SettingsRow::make('DNS resolver',match(true){$endpoint!==null=>Value::fact(Fact::names([$endpoint->host]),$endpoint->ip),
            $forced||$reason===null=>Value::plain(Plain::ServerDefault),default=>Value::state(State::NotSet,Reader::Staff,$reason)})
            ->help($endpoint===null?'The panel uses its server’s settings for public DNS lookups. Changing the resolver leaves live records alone.':'If the lookup fails, we can retry with the server’s resolver.');
        if(!$forced){$resolver->actions(...($endpoint===null?[]:[$this->testResolver()]),...[Sheet::edit($this->editResolver(),'DNS resolver')]);}
        return [...($forced?[Row::notice('resolver-forced',Value::state(State::NotSupported,Reader::Staff,$reason))]:[]),...$rows,$resolver];
    }
    private static function canManageDns(): bool{return Staff::can(DnsTemplateWrites::VIEW)&&Staff::can(DnsTemplateWrites::MANAGE);}
    private function testResolver(): Action
    {
        return Sheet::button(Action::make('check')->label('Test'))->extraAttributes(['aria-label'=>'Test DNS resolver'])->visible(fn()=>self::canManageDns())->action(static function(): void {
            abort_unless(self::canManageDns(),403);$result=app(DnsResolverSettings::class)->check();
            $notice=Notification::make()->title($result['message']);($result['ok']?$notice->success():$notice->warning())->send();
        });
    }
    private function editResolver(): Action
    {
        $saved=fn(): ?DohEndpoint=>app(DnsResolverSettings::class)->configuration()[0];$custom=fn(Get $get)=>$get('resolver')==='custom';
        $check=static fn(\Closure $endpoint,string $refusal)=>fn()=>static function($attribute,$value,$fail)use($endpoint,$refusal): void {try{$endpoint((string)$value);}catch(\Throwable){$fail($refusal);}};
        return Action::make('resolver')->modalHeading('Edit DNS resolver')->modalDescription('Live DNS records stay the same.')->modalSubmitActionLabel('Save')->modalWidth('lg')
            ->visible(fn()=>self::canManageDns())
            ->schema([Radio::make('resolver')->label('DNS resolver')->options(['default'=>'Server default','custom'=>'Custom'])->required()->live()->default(fn()=>$saved()===null?'default':'custom'),
                TextInput::make('host')->label('Hostname or URL')->required()->maxLength(2048)->visible($custom)->default(fn()=>$saved()?->url??DohEndpoint::HOST)
                    ->rules([$check(static fn(string $host)=>DohEndpoint::at($host,DohEndpoint::IP),'Use a public hostname, such as '.DohEndpoint::HOST.'.')]),
                TextInput::make('ip')->label('IP address')->required()->maxLength(45)->visible($custom)->default(fn()=>$saved()?->ip??DohEndpoint::IP)
                    ->rules([$check(static fn(string $ip)=>DohEndpoint::at(DohEndpoint::HOST,$ip),'Use a public IPv4 or IPv6 address.')])])
            ->action(static function(array $data): void {
                abort_unless(self::canManageDns(),403);$settings=app(DnsResolverSettings::class);
                if($data['resolver']==='custom'){$settings->save(DohEndpoint::at((string)$data['host'],(string)$data['ip'])->url,(string)$data['ip']);}else{$settings->clear();}
                Notification::make()->success()->title('Saved')->send();
            });
    }
}
