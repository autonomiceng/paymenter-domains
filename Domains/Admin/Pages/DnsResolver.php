<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Pages;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{HelpHint,StaffTabs};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Row,SettingsRow,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{SettingsPage,Section};
use Paymenter\Extensions\Servers\Domains\Dns\{DnsResolverSettings, DohEndpoint};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactStepRetries;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Plain,Reader,State};
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites;
class DnsResolver extends SettingsPage
{
    protected static string|\UnitEnum|null $navigationGroup='Domains';
    protected static bool $shouldRegisterNavigation=false;
    protected static ?string $slug='dns-resolver';
    public static function canAccess(): bool{return Staff::can(DnsTemplateWrites::VIEW);}
    public function mount(): void{abort_unless(self::canAccess(),403);}
    public function getSubNavigation(): array{return StaffTabs::domains('Settings');}
    private static function requireManage(): void{abort_unless(self::canAccess()&&Staff::can(DnsTemplateWrites::MANAGE),403);}
    /** One resolver form: in the header once a resolver is saved, otherwise as the fix in the Resolver row. */
    private function edit(string $name): Action
    {
        $saved=fn()=>app(DnsResolverSettings::class)->configuration()[0];
        return Action::make($name)->label('Edit resolver')->modalHeading('Edit resolver')->modalSubmitActionLabel('Save')
            ->schema([
                TextInput::make('url')->label('Resolver URL (DNS over HTTPS)')->required()->maxLength(2048)->default(fn()=>$saved()?->url??DohEndpoint::URL)
                    ->helperText('Default: '.DohEndpoint::URL)->hintAction(HelpHint::make('Checked domain names are sent to this resolver.'))
                    ->rules([fn()=>function($attribute,$value,$fail): void{try{new DohEndpoint($value,DohEndpoint::IP);}catch(\Throwable){$fail('Use an HTTPS URL with a public hostname.');}}]),
                TextInput::make('ip')->label('Resolver IP address')->required()->maxLength(45)->default(fn()=>$saved()?->ip??DohEndpoint::IP)
                    ->helperText('Default: '.DohEndpoint::IP.". The resolver's public IP.")
                    ->rules([fn()=>function($attribute,$value,$fail): void{try{if(!is_string($value)){throw new \InvalidArgumentException;}new DohEndpoint(DohEndpoint::URL,$value);}catch(\InvalidArgumentException){$fail('Use a public IPv4 or IPv6 address.');}}]),
            ])->action(function(array $data): void{
                self::requireManage();app(DnsResolverSettings::class)->save($data['url'],$data['ip']);
                unset($this->cachedSchemas['content']);Notification::make()->title('Resolver saved')->success()->send();
            });
    }
    private function getHeaderActionsList(): array
    {
        return [$this->edit('configure')->color('gray')->visible(fn()=>Staff::can(DnsTemplateWrites::MANAGE)&&app(DnsResolverSettings::class)->configuration()[0]!==null),
            Action::make('check')->label('Test resolver')->color('gray')->visible(fn()=>Staff::can(DnsTemplateWrites::MANAGE)&&app(DnsResolverSettings::class)->configuration()[0]!==null)
                ->action(function(): void{
                    self::requireManage();$result=app(DnsResolverSettings::class)->check();
                    $notice=Notification::make()->title($result['message']);($result['ok']?$notice->success():$notice->warning())->send();
                })];
    }
    /** What the system does with a paid order on its own (Ilya, Nov 13, 2026). Read-only: each timing is the constant the
     * scheduler uses, so the page can't drift from the code. */
    private function automaticActions(): Section
    {
        $tries=count(ContactStepRetries::WAITS);
        return Section::make('Automatic actions',[
            SettingsRow::make('Name taken',Value::plain(Plain::AccountCredit,'On the next check. Also premium names and names the registrar refuses.')),
            SettingsRow::make('Registrar balance short',Value::fact(Fact::waits([FundsWaits::WAIT_DAYS*86400]),'Then the customer gets account credit.')),
            // General on purpose (Ilya, Nov 14, 2026): today only a contact step feeds it (ContactStepRetries::candidate).
            SettingsRow::make('Stopped by our checks',Value::fact(Fact::waits(ContactStepRetries::WAITS),'Retried '.$tries.' times, then staff release it, or cancel and refund it.'))
                ->help('Orders our checks stop before they reach the registrar, such as when contact details couldn\'t be set up.'),
            SettingsRow::make('Orders turned back on',Value::plain(Plain::BackToQueue)),
        ],null,'automatic-actions');
    }
    protected function head(): Head { return Head::make('Domains', Reader::Staff); }
    protected function actions(): array { return $this->getHeaderActionsList(); }
    protected function sections(): array
    {
        abort_unless(self::canAccess(),403);
        [$endpoint,$reason,$forced]=app(DnsResolverSettings::class)->configuration();
        $staff=Reader::Staff;
        $fix=Staff::can(DnsTemplateWrites::MANAGE)?$this->edit('edit')->link():null;
        // No saved resolver is a choice, not a fault: checks use the server's resolver. Only unreadable settings warn.
        $resolver=SettingsRow::make('Resolver',$endpoint?Value::fact(Fact::names([$endpoint->host])):($forced||$reason===null?Value::plain(Plain::ServerDefault):Value::state(State::NotSet,$staff,$reason)))
            ->help("If the resolver fails, checks retry once with the server's resolver.");
        if(!$endpoint&&!$forced&&$fix!==null){$resolver->actions($fix);}
        return [
            Section::make('Registrar settings',[
                SettingsRow::make('Registrar refresh',Value::plain(Plain::Daily,'Sync now also reads DNS, SRV, DS and glue.'))
                    ->help('Registrar changes come from the registrar only.'),
                SettingsRow::make('Read failure emails',Value::plain(Plain::None,'Failures show on the domain page.')),
            ]),
            $this->automaticActions(),
            Section::make('DNS resolver',[
                ...($forced?[Row::notice('resolver-forced',Value::state(State::NotSupported,$staff,$reason))]:[]),
                $resolver,
                ...($endpoint!==null?[SettingsRow::make('Resolver IP address',Value::fact(Fact::ip($endpoint->ip)??Fact::code($endpoint->ip)))]:[]),
            ]),
        ];
    }
}
