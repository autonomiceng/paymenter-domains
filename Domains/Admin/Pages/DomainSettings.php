<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Pages;
use Filament\Actions\Action;
use Filament\Forms\Components\{Radio,TextInput};
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{SettingsActions,SiteRuleActions};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{DefaultNameservers,Sheet,StaffTabs};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Row,SettingsRow,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{SettingsPage,Section};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee,PricingRule,PricingRules};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\SettingsCatalogue;
use Paymenter\Extensions\Servers\Domains\Dns\{DnsResolverSettings,DohEndpoint};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsTemplateWrites,SiteDnsDefault};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Plain,Reader,State};
use Paymenter\Extensions\Servers\Domains\Data\PrivacyMode;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles,RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactStepRetries;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderDelivery;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\SuggestedEndings;
/** Domains > Settings: every rule that holds for all registrar accounts, once. The rules staff can change come first, the fixed outcomes last. */
class DomainSettings extends SettingsPage
{
    /** Rows a sentence elsewhere links to. */
    public const PRICING='row-default-pricing';
    public const NAMESERVERS='row-nameservers-for-new-domains';
    protected static bool $shouldRegisterNavigation=false;
    protected static ?string $slug='domain-settings';
    /** The row a link came for. */
    #[Locked] public ?string $row=null;
    public static function canAccess(): bool{return Staff::can();}
    public function mount(): void{Staff::requireView();$row=request()->query('row');$this->row=is_string($row)?$row:null;}
    /** The page at one of its rows, or null for staff who can't open it. */
    public static function at(string $row): ?string
    { return self::canAccess()?self::getUrl(['row'=>$row]).'#'.$row:null; }
    public function getSubNavigation(): array{return StaffTabs::domains('Settings');}
    protected function head(): Head { return Head::make('Domains',Reader::Staff); }
    protected function actions(): array { return []; }
    /** A saved row redraws with its new value. */
    protected function afterActionCalled(Action $action): void{unset($this->cachedSchemas['content']);}
    protected function sections(): array
    {
        Staff::requireView();
        return [
            Section::make('Prices',[$this->defaultPricing(),
                self::rule('price_freshness',SiteRuleActions::priceAge(),'Older registrar prices block new orders.')->help('Prices sync daily.')]),
            Section::make('New orders',[
                SettingsRow::make('Search suggestions',Value::fact(Fact::names(array_map(static fn(string $ending)=>'.'.$ending,SuggestedEndings::saved()))))
                    ->actions(Sheet::edit(SiteRuleActions::searchSuggestions(),'Search suggestions'))->help('After the requested name, we check these TLDs in order.'),
                self::orderReview(),
                self::rule('unpaid_hold',SiteRuleActions::unpaidOrders(),'Orders stay open while payment is in progress.')->help('Once an order closes, another customer can order the same name here.')]),
            Section::make('WHOIS privacy',self::privacyRows()),
            Section::make('Renewals',[
                self::rule('renewal_billing',SiteRuleActions::renewalInvoices())->help('For domains with Auto-renew on.'),
                self::reminders(),
                SettingsRow::toggle('Early renewal',SiteRules::on('early_renewal'),SiteRuleActions::toggle('early_renewal'))->help('Customers can pay before the scheduled renewal invoice goes out. We only issue an invoice if the registrar account can send renewals.'),
                self::lateRenewal()]),
            Section::make('DNS',$this->dns()),
            self::paidOrders(),
        ];
    }
    private static function privacyRows(): array
    {
        $rows=[];
        foreach (Profiles::all() as $key=>$profile) {
            $row=SettingsRow::make($profile->name,Value::fact(Fact::words(SiteRules::PRIVACY[SiteRules::privacy($key)])));
            if ($profile->privacy===PrivacyMode::Free) { $row->actions(Sheet::edit(SiteRuleActions::privacy($key,$profile->name),'WHOIS privacy')); }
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
        try{$value=Value::fact(Fact::words(PricingRule::describe((new PricingRules)->defaultRule())),'Card fee '.CardFee::describe(CardFee::read()).' per payment. '.SettingsActions::usedBy(SettingsCatalogue::followers()));}
        catch(\DomainException|\InvalidArgumentException){$value=Value::state(State::CouldntRead,Reader::Staff,'Edit it to save a new value.');}
        return SettingsRow::make('Default pricing',$value)->help('A TLD can use its own pricing rule.')->actions(Sheet::edit(SettingsActions::defaultPricing(),'Default pricing'))->target($this->row===self::PRICING);
    }
    private static function orderReview(): SettingsRow
    {
        $limits=NewAccountLimits::read();
        return SettingsRow::make('Order review',$limits===null?Value::state(State::CouldntRead,Reader::Staff,'Staff review every order until you save a new value.')
            :Value::fact(Fact::words('Over '.MoneyDisplay::charge(PricingRule::decimal($limits['limit_minor'])).' per order'),'Staff review larger orders unless the customer has a payment older than '.$limits['age_days'].' '.($limits['age_days']===1?'day':'days').'.'))
            ->actions(Sheet::edit(SiteRuleActions::orderReview(),'Order review'))->help('Payment history decides, even for an old account.');
    }
    /** The saved days stay in view while the emails are off. */
    private static function reminders(): SettingsRow
    {
        $saved=SiteRules::read('reminders');$edit=Sheet::edit(SiteRuleActions::reminders(),'Reminder emails');$on=$saved['enabled']??false;
        $sub=($on?'':'Saved schedule: ').SiteRules::describe('reminders',$saved).($on&&ReminderDelivery::mailOff()?'. Mail is not set up. Set up and enable email in Settings → Mail.':'');
        $row=$saved===null?SettingsRow::make('Reminder emails',Value::state(State::CouldntRead,Reader::Staff,'No reminders go out until you save new days.'))->actions($edit)
            :SettingsRow::toggle('Reminder emails',$on,SiteRuleActions::toggle('reminders'),$sub)->also($edit);
        return $row->help('We skip reminders while payment is in progress.');
    }
    private static function lateRenewal(): SettingsRow
    {
        $profiles=RegistrarRegistry::lateRenewals();
        $names=array_map(static fn($p)=>$p->lateEndings===null ? $p->name.' domains'
            : '.'.implode(', .',$p->lateEndings).' domains at '.$p->name,$profiles);
        $warning=implode(' ',array_filter(array_column($profiles,'lateWarning')));
        return SettingsRow::toggle('Late renewal',SiteRules::on('late_renewal'),SiteRuleActions::toggle('late_renewal',$warning),
            $names?'Eligible '.implode(' and eligible ',$names).' only.':null)
            ->help('Once the registrar confirms eligibility, customers can renew for one year at current cost plus the usual margin. Auto Pay skips late renewals. Domains in redemption need support.');
    }
    /** @return list<Row> The resolver only for staff who may see DNS settings. */
    private function dns(): array
    {
        $default=SiteDnsDefault::profile();$canEdit=Staff::canEditDefaultDns();
        $problem=SiteDnsDefault::refusal($canEdit)??($default?null:($canEdit?SiteDnsDefault::MISSING:SiteDnsDefault::ASK));
        $value=match(true){$problem===null=>Value::fact(Fact::names([$default->name]),DefaultNameservers::summary((array)$default->nameservers)),
            $default!==null=>Value::state(State::NeedsReview,Reader::Staff,$default->name.'. '.$problem),default=>Value::state(State::NotSet,Reader::Staff,$problem)};
        $rows=[SettingsRow::make('Nameservers for new domains',$value)->actions(DefaultNameservers::choose())->target($this->row===self::NAMESERVERS)];
        if(!Staff::can(DnsTemplateWrites::VIEW)){return $rows;}
        [$endpoint,$reason,$forced]=app(DnsResolverSettings::class)->configuration();
        // No saved resolver is a choice, not a fault: checks use the server's resolver. Only unreadable settings warn.
        $resolver=SettingsRow::make('Resolver',match(true){$endpoint!==null=>Value::fact(Fact::names([$endpoint->host]),$endpoint->ip),
            $forced||$reason===null=>Value::plain(Plain::ServerDefault),default=>Value::state(State::NotSet,Reader::Staff,$reason)})
            ->help($endpoint===null?'Checks public DNS using the server’s resolver.':'Checks public DNS. If the lookup fails, we retry once with the server’s resolver.');
        if(!$forced){$resolver->actions(...($endpoint===null?[]:[$this->testResolver()]),...[Sheet::edit($this->editResolver(),'Resolver')]);}
        return [...($forced?[Row::notice('resolver-forced',Value::state(State::NotSupported,Reader::Staff,$reason))]:[]),...$rows,$resolver];
    }
    private static function canManageDns(): bool{return Staff::can(DnsTemplateWrites::VIEW)&&Staff::can(DnsTemplateWrites::MANAGE);}
    private function testResolver(): Action
    {
        return Sheet::button(Action::make('check')->label('Test'))->extraAttributes(['aria-label'=>'Test resolver'])->visible(fn()=>self::canManageDns())->action(static function(): void {
            abort_unless(self::canManageDns(),403);$result=app(DnsResolverSettings::class)->check();
            $notice=Notification::make()->title($result['message']);($result['ok']?$notice->success():$notice->warning())->send();
        });
    }
    private function editResolver(): Action
    {
        $saved=fn(): ?DohEndpoint=>app(DnsResolverSettings::class)->configuration()[0];$custom=fn(Get $get)=>$get('resolver')==='custom';
        $check=static fn(\Closure $endpoint,string $refusal)=>fn()=>static function($attribute,$value,$fail)use($endpoint,$refusal): void {try{$endpoint((string)$value);}catch(\Throwable){$fail($refusal);}};
        return Action::make('resolver')->modalHeading('Edit resolver')->modalDescription('Only DNS lookups change. Live DNS records stay the same.')->modalSubmitActionLabel('Save')->modalWidth('lg')
            ->visible(fn()=>self::canManageDns())
            ->schema([Radio::make('resolver')->label('Resolver')->options(['default'=>'Server default','custom'=>'Custom'])->required()->live()->default(fn()=>$saved()===null?'default':'custom'),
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
    /** What happens by itself to a paid order before the registrar has it. Read-only: each timing is the constant the
     * scheduler uses, so the page can't drift from the code (Ilya, Nov 13, 2026). */
    private static function paidOrders(): Section
    {
        return Section::make('Paid orders awaiting submission',[
            SettingsRow::make('Name taken',Value::fact(Fact::words('Account credit on the next check'),'Also applies to premium names and names the registrar refuses.')),
            SettingsRow::make('Registrar balance short',Value::fact(Fact::words('Account credit after '.Fact::waits([FundsWaits::WAIT_DAYS*86400])->text))),
            // General on purpose (Ilya, Nov 14, 2026): today only a contact step feeds it (ContactStepRetries::candidate).
            SettingsRow::make('Order checks failed',Value::fact(Fact::words('Retry after '.Fact::waits(ContactStepRetries::WAITS)->text),'If all retries fail, staff release the order or cancel and refund it.'))
                ->help('For example, we couldn’t set up the domain contacts.'),
        ],null,'paid-orders');
    }
}
