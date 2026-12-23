<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Pages;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Panel;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{RegistrarPage, RegistrarRows, Sheet};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{LiveActivationAction, PriceFreshnessAction, RestoreCostAction, SettingsActions};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RestoreCost;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, EnomLiveActivation, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{AccountChecklist, RegistrarFacts, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Row,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{DetailPage,Section};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueFreshness, StaffCatalogue};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Tld};
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus,Fact,Plain,Reader,StaffTime,State};
/** One registrar account (a Domains server): its own state in the head, then Account, Balance, Sales,
 * Renewals and Domain settings, with System checks on the rail. Reached from the Registrars list. Each switch sits with
 * what it controls; a link that came for a switch lands on it. A cause the head used to say opens the section it concerns. */
class RegistrarAccount extends DetailPage
{
    use RegistrarPage { mount as private openAccount; afterActionCalled as private accountActionCalled; head as private accountHead; }
    /** Read projections shared by the sheet and rail within this request; never in a Livewire snapshot. */
    private ?array $checklist = null;
    private ?array $balance = null;
    private ?array $sales = null;
    private ?array $checks = null;
    /** The notice for the one connection problem that stops every registrar request. The rows it blocks point to it. */
    private ?Row $pause = null;
    protected static ?string $slug = 'registrar-account';
    protected static bool $shouldRegisterNavigation = false;
    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;
    /** The switch a link came for (RegistrarFacts::SWITCHES). */
    #[Locked] public ?string $switch = null;
    public static function canAccess(): bool { return Staff::can(); }
    public static function getRoutePath(Panel $panel): string { return '/'.static::getSlug($panel).'/{account}'; }
    public function mount(int $account): void
    {
        $this->openAccount($account);
        $switch = request()->query('switch');$this->switch = is_string($switch) && isset(RegistrarFacts::SWITCHES[$switch]) ? $switch : null;
    }

    /** Rebuild the page after a System checks action changed what it shows. */
    private function resetContent(): void { $this->checklist = null; $this->balance = null; $this->sales = null; $this->checks = null; unset($this->cachedSchemas['content']); }
    protected function afterActionCalled(Action $action): void
    { $this->resetContent(); $this->accountActionCalled($action); }
    protected function saleSnapshots(Account $account): ?array
    {
        if ($this->sales !== null) { return $this->sales; }
        $catalogue = StaffCatalogue::routed();
        if ($catalogue === null) { return null; }
        $binding = AccountBindings::binding($account);
        $sales = [];
        Tld::where('server_id', $binding->serverId)->where('account_fingerprint', $binding->fingerprint)
            ->chunkById(StaffCatalogue::ACCOUNT_BATCH, function ($rows) use ($catalogue, &$sales): void {
                $sales += $catalogue->accountSales($rows);
            });
        return $this->sales = $sales;
    }
    private function checklist(Account $account): array
    {
        return $this->checklist ??= array_column([
            ...AccountChecklist::setup($account, $this->status(), sales: fn () => $this->saleSnapshots($account)),
            ...AccountChecklist::renewals((int) $account->server_id, fn () => $this->saleSnapshots($account)),
        ], null, 'label');
    }
    private function balance(Account $account): array { return $this->balance ??= RegistrarFacts::balance($account, $this->status()); }
    public function checkBalance(): void
    {
        $server=$this->account;$code=app(RegistrarBalances::class)->refresh($server);$record=Account::where('server_id',$server)->first();
        $toast=Notification::make()->title(match($code){'refreshed'=>'Balance updated','rate_limited'=>'Wait a minute before checking again.',default=>"Couldn't check balance"})
            ->body(match($code){'configuration_unavailable'=>'Check the account settings in the System checks.',
                'test_call_refused'=>$record?->environment==='live'?'Our live Enom safety check stopped this request. Check our daily safety limits on this page.':RegistrarFacts::testCallFacts($record),default=>null});
        match($code){'refreshed'=>$toast->success(),'rate_limited'=>$toast->warning(),default=>$toast->danger()};
        $toast->send();
    }
    public function checkBalanceAction(): Action
    { return Sheet::button(Action::make('checkBalance')->label('Check balance')->visible(fn () => RegistrarFacts::connected($this->record(), $this->status()))->action(fn () => $this->checkBalance())); }

    protected function sections(): array
    {
        Staff::requireView();$s = $this->server();$a = $this->record();
        if (!$a) {
            $checks = app(StaffSettingsWrites::class)->connectionAvailable();
            $cause = $checks ? null : 'Ask your site admin to enable registrar connection checks.';
            return [Section::make('Account', [...$this->notice('account'), Row::make('Registrar', Value::plain(Plain::None, $cause)),
                Row::make('Domains', Value::fact(Fact::count(Domain::where('server_id', $s->id)->count())))], null, 'account')];
        }
        $this->pause = ($this->status()['paused'] ?? false) ? $this->pauseNotice() : null;
        $rows = [...$this->checklist($a), 'WHOIS privacy' => self::whois($a)];
        $pick = fn (string ...$labels) => array_values(array_filter(array_map(fn (string $label) => $rows[$label] ?? null, $labels)));
        $balance = RegistrarFacts::connected($a, $this->status())
            ? Section::make('Balance', $this->rows($this->balanceRows($a)), null, 'usage')
            : null;
        if ($balance !== null && ($funds = $this->balance($a)['funds'])) { $balance = $balance->link(Sheet::link('add_funds', 'Add funds', $funds, external: true)); }
        return [
            ...array_map(Section::notice(...), [...($this->pause === null ? [] : [$this->pause]), ...$this->notice('paid-orders')]),
            Section::make('Account', [...$this->notice('account'), ...$this->rows([...$this->accountRows($a), ...$pick('API connection'), ...$this->activityRows($s, $a)])], null, 'account'),
            ...($balance === null ? [] : [$balance]),
            Section::make('Sales', [...$this->notice('sales'), ...$this->rows($pick('Orders', 'Registrations', AccountChecklist::TRANSFER_LABEL, 'What you sell', 'TLD prices')),
                ...$this->rows([$this->freshness($s, $a)]), ...$this->rows($pick('Customer pays', 'Card fee')), ...$this->liveSales($a)], null, 'sales'),
            Section::make('Renewals', [...$this->rows($pick('Renewals', 'Customer can renew early', 'Late renewal')), ...$this->rows($this->restoreCost($a)),
                ...$this->rows($pick('Scheduled renewals', 'Selected TLD terms'))], null, 'renewal'),
            Section::make('Renewal invoices and reminders', $this->rows($pick('Reminder emails', 'Reminder schedule', 'Invoice issued', 'Invoice due', 'Unpaid hold')), null, 'renewal-invoices'),
            Section::make('Domain settings', [$this->newDomainsUse($a), ...$this->rows($pick('DNS, nameservers and contacts', 'DNS tools', 'WHOIS privacy'))], null, 'settings'),
        ];
    }
    protected function rail(): array
    {
        $checks = $this->checks();
        return [Section::make('System checks', [RegistrarRows::checks([...$checks['failing'], ...$checks['passing']])], null, 'system_checks')];
    }
    /** On a phone the System checks sit under the whole page, so the head links to them while one needs staff. */
    protected function head(): Head
    {
        $failing = count($this->checks()['failing']);
        return $failing === 0 ? $this->accountHead()
            : $this->accountHead()->link($failing.' '.($failing === 1 ? 'check needs' : 'checks need').' attention', '#content.system_checks', phone: true);
    }
    /** System checks for this account, failing first, without what the page's connection notice already says. @return array{failing:list<array>,passing:list<array>} */
    public function checks(): array
    {
        if ($this->checks !== null) { return $this->checks; }
        $system = AccountChecklist::system();$a = $this->record();
        if ($a) {
            $paused = $this->status()['paused'] ?? false;
            if (!$paused) { array_unshift($system['failing'], ...AccountChecklist::pausedChecks($this->checklist($a))); }
            $runtime = AccountChecklist::runtime($a);
            if ($runtime['value'] !== null || !$paused) { $system[$runtime['value'] === null ? 'failing' : 'passing'][] = $runtime; }
            $alerts = AccountChecklist::alerts($a);$system[$alerts['tone'] === 'success' ? 'passing' : 'failing'][] = $alerts;
            if ($this->status()['label'] === AccountStatus::SET['not_selling'][0]) { $system['failing'][] = AccountChecklist::notSelling($a, (string) $this->status()['reason']); }
        }
        return $this->checks = $system;
    }
    /** Cause and effect in one line, with the one fix staff have here. */
    private function pauseNotice(): Row
    {
        $status = $this->status();$url = RegistrarFacts::requestsUrl($this->account, RegistrarFacts::OPEN_REQUESTS);
        $requests = $url === null ? 'Registrar requests' : '<a class="domains-panel-link" href="'.e($url).'">Registrar requests</a>';
        return Row::noticeText('connection', Value::fact(Fact::names([$status['reason']]), $status['step'])->tagged(new HtmlString($requests.' are paused.')),
            $status['act'] && $status['step'] === null ? Sheet::button($this->setup('configure')) : null);
    }
    /** The section's one notice: the account's cause for the section it concerns, the site-wide sales gap, or the hold on
     * paid orders. Two causes in one section read as one notice with the first one's word and action. @return list<Row> */
    private function notice(string $section): array
    {
        $status = $this->status();$label = $status['label'];$a = $this->record();$items = [];
        // The API connection row says why a connected account failed or is off; without an account the Account section says it.
        $connection = in_array($label, [AccountStatus::SET['connection_failed'][0], AccountStatus::SET['not_connected'][0]], true);
        if ($section === 'account' && $connection && !$a && $status['reason'] !== null) {
            $items[] = [$label === AccountStatus::SET['not_connected'][0] ? State::NotConnected : State::ConnectionFailed, $status['reason'], null];
        }
        if ($section === 'sales') {
            if ($label === AccountStatus::SET['orders_paused'][0] && $status['reason'] !== null) { $items[] = [State::Stopped, $status['reason'], null]; }
            if ($label === AccountStatus::SET['not_selling'][0] && $status['reason'] !== null && $a) {
                $items[] = [State::NotForSale, $status['reason'], AccountChecklist::notSelling($a, (string) $status['reason'])['buttons'][0] ?? null];
            }
            foreach (\Paymenter\Extensions\Servers\Domains\Admin\Support\CatalogueSalesNotice::lines() as $line) { $items[] = [State::NeedsReview, $line, null]; }
        }
        if ($section === 'paid-orders') {
            foreach (PaidUncertainty::holds($this->account) as $h) {
                $items[] = [$h['state'], PaidUncertainty::line($h), $h['url'] ? Sheet::link('paid_request_'.$h['server_id'], $h['label'], $h['url']) : null];
            }
        }
        if ($items === []) { return []; }
        $action = array_values(array_filter(array_column($items, 2)))[0] ?? null;
        $line = implode(' ', array_map(static fn (array $i): string => (string) RegistrarRows::sentence($i[1]), $items));
        return [Row::notice($section.'-cause', Value::state($items[0][0], Reader::Staff, $line, 'registrar-'.$this->account.'-'.$section), $action)];
    }
    /** Rows with their action column. A value of On or Off with a control is a switch; a switch a link can name is its target. @return list<Row> */
    private function rows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $isSwitch = in_array($r['value'], ['On', 'Off'], true) && (!empty($r['buttons']) || $r['action'] || $r['cause']);
            $control = $isSwitch ? ($r['buttons'][0] ?? ($r['action'] ? $this->setup($r['action']) : null)) : null;
            [, $link] = RegistrarRows::line($r['cause'] ?? null, 'row');
            $row = RegistrarRows::row($r, $isSwitch ? [] : [...$this->side($r), $link], $control !== null && $control->isVisible() ? $control : null);
            // Checking the balance or syncing prices calls the registrar, so the notice blocks both.
            if ($this->pause !== null && in_array($r['label'], ['Balance', 'TLD prices'], true) && $r['buttons'][0]->isVisible()) { $row->blockedBy($this->pause); }
            if ($r['label'] === 'Balance') { $row->key('balance')->target(request()->query('review') === 'balance'); }
            $name = array_search($r['label'], RegistrarFacts::SWITCHES, true);
            $out[] = $name === false ? $row : $row->key('switch-'.$name)->target($name === $this->switch);
        }
        return $out;
    }
    /** A row's action column. Rows that change a saved value say Edit. */
    private function side(array $r): array
    {
        $edit = $r['edit'] ?? false;
        if (!empty($r['buttons'])) { return $edit ? [Sheet::edit($r['buttons'][0], $r['label'])] : $r['buttons']; }
        if (!$r['action']) { return []; }
        return [$edit || !in_array($r['action'], ['probe', 'configure'], true) ? Sheet::edit($this->setup($r['action']), $r['label']) : Sheet::button($this->setup($r['action']))];
    }
    private function setup(string $name): Action { return SettingsActions::setup($this->account, $this->reviewStamp, $name); }
    /** A value with no fix of its own. */
    private static function fact(string $label, ?string $value, string|Htmlable|null $cause = null, ?string $help = null): array
    { return ['label' => $label, 'value' => $value, 'tone' => null, 'cause' => $cause, 'action' => null, 'help' => $help]; }
    /** The default nameservers as they apply here: the template, its nameservers and Change, which opens Domains > DNS templates.
     * Change and the fix need both that page and the right to change the default; other staff are told who can. */
    private function newDomainsUse(Account $a): Row
    {
        $canEdit = Staff::canEditDefaultDns() && RoutingProfileResource::canViewAny();$default = SiteDnsDefault::profile();$refusal = SiteDnsDefault::refusal($canEdit);
        $cause = $refusal ?? ($default
            ? self::nameserverSummary((array) $default->nameservers)
            : 'New registrations have no site-default nameservers. '.($a->registrar_key === 'namesilo' ? 'NameSilo needs explicit nameservers before an order can be sent. ' : '').($canEdit ? 'Choose one in Domains > DNS templates.' : SiteDnsDefault::ASK));
        try { $url = $canEdit ? RoutingProfileResource::getUrl() : null; } catch (\Throwable) { $url = null; }
        // A saved template this registrar can't use is set, but staff must change it before orders can go out.
        $fact = $refusal ? [...self::fact('New domains use', $default?->name ?? State::NeedsReview->label(), $cause), 'state' => State::NeedsReview] : self::fact('New domains use', $default?->name, $cause);
        return RegistrarRows::row($fact, $url ? [Action::make('new_domains_use')->label('Change')->link()->size('sm')->url($url)] : []);
    }
    private static function nameserverSummary(array $nameservers): ?string
    {
        $first = reset($nameservers);
        $more = count($nameservers) - 1;
        return is_string($first) && $first !== '' ? $first.($more > 0 ? ' and '.$more.' more' : '').'.' : null;
    }
    /** Enom charges for WHOIS privacy and this site does not sell it. */
    private static function whois(Account $a): array
    {
        return $a->registrar_key === 'enom'
            ? self::fact('WHOIS privacy', State::NotForSale->label())
            : self::fact('WHOIS privacy', 'Free when supported by the TLD.');
    }
    private function accountRows(Account $a): array
    {
        $rows = [self::fact('Registrar', TldFacts::registrar($a->registrar_key)), self::fact('Mode', RegistrarFacts::mode($a), null, RegistrarFacts::MODE_HELP)];
        if ($a->registrar_key === 'enom') {
            $user = RegistrarFacts::apiUser($a);
            $rows[] = $this->pause !== null ? [...self::fact('API user', $user), 'state' => $user === null ? State::CouldntRead : null, 'mono' => true, 'quiet' => true]
                : [...self::fact('API user', $user, $user === null ? 'Identity not verified yet.' : null), 'action' => 'configure', 'edit' => true, 'mono' => true];
        }
        if ($a->registrar_key === 'enom' && $a->environment === 'live') {
            try { $fingerprint = AccountBindings::binding($a)->fingerprint; } catch (\Throwable) { $fingerprint = null; }
            // Operators copy it into domains.enom_live.accounts (release-runbook.md).
            $copy = $fingerprint === null ? [] : [Action::make('copy_live_account_id')->label('Copy')->link()->size('sm')
                ->extraAttributes(['data-copy' => e($fingerprint)])
                ->alpineClickHandler('window.navigator.clipboard.writeText($el.dataset.copy)')];
            $rows[] = [...self::fact('Live account ID', $fingerprint, $fingerprint === null ? "Saved credentials can't be read. Use Edit on API user." : null), 'mono' => true, 'buttons' => $copy];
        }
        return $rows;
    }
    private function balanceRows(Account $a): array
    {
        $b = $this->balance($a);
        $checked = $b['value'] === null ? $b['cause'] : 'Checked '.StaffTime::at($b['checked']).'.';
        if ($b['value'] === null && $b['attempted'] && $this->pause === null) { $checked .= ' Last attempt '.StaffTime::at($b['attempted']).'.'; }
        return [
            [...self::fact('Balance', $b['value'], $checked), 'state' => $b['low'] ? State::LowBalance : $b['missing'], 'quiet' => $this->pause !== null && !$b['low'], 'buttons' => [$this->checkBalanceAction()]],
            self::fact('Due in 30 days', $b['due'], RegistrarFacts::dueLine(RegistrarFacts::dueGap($a, $b)), RegistrarFacts::DUE_HELP),
        ];
    }
    private function activityRows(Server $s, Account $a): array
    {
        $rows = [];
        $calls = RegistrarFacts::calls($a);
        if ($calls && $a->registrar_key === 'namesilo') {
            $breakdown = Sheet::button(Action::make('api_calls')->label('View calls')->modalWidth('md')
                ->modalHeading('API calls, today (UTC)')
                ->modalContent(function () {
                    Staff::requireView();
                    return view('domains::admin.api-calls', ['calls'=>RegistrarFacts::nameSiloCalls($this->record())]);
                })
                ->modalSubmitAction(false)->modalCancelActionLabel('Close'));
            $rows[] = [...self::fact('API calls, today (UTC)', $calls['value'], $calls['sub'], $calls['help']), 'tone'=>$calls['tone'], 'state'=>$calls['state'], 'buttons'=>[$breakdown]];
        } elseif ($calls) { $rows[] = [...self::fact($a->environment === 'live' ? 'API calls, today (UTC)' : 'API calls, this 24-hour window', $calls['value'], $calls['sub'], $calls['help']), 'tone' => $calls['tone'], 'state' => $calls['state'], 'edit' => true, 'buttons' => [$this->setup('call_limits')]]; }
        try { $domains = DomainResource::getUrl('index', ['filters' => ['server_id' => ['value' => (string) $s->id]]]); } catch (\Throwable) { $domains = null; }
        $rows[] = [...self::fact('Domains', (string) Domain::where('server_id', $s->id)->count()), 'buttons' => [Sheet::link('view_domains', 'View domains', $domains)]];
        // Keep one link so the value and its counts remain readable on phones.
        $requests = RegistrarFacts::requests((int) $s->id);
        $statuses = $requests['statuses'];
        $review = ($statuses['on_hold'] ?? 0) + ($statuses['under_review'] ?? 0);
        $parts = [];
        foreach (['delayed' => 'delayed', 'awaiting_payment' => 'unpaid', 'action_required' => 'action required', 'in_progress' => 'checking'] as $key => $label) {
            if ($statuses[$key] ?? 0) { $parts[] = $statuses[$key].' '.$label; }
        }
        if ($review) { $parts[] = $review.' under review'; }
        $rows[] = [...self::fact('Registrar requests', $requests['open'].' open', $parts === [] ? null : ucfirst(implode(', ', $parts)).'.'),
            'buttons' => [Sheet::link('view_requests', 'View requests', RegistrarFacts::requestsUrl((int) $s->id, RegistrarFacts::OPEN_REQUESTS))]];
        return $rows;
    }
    private function freshness(Server $s, Account $a): array
    {
        $freshness=CatalogueFreshness::readableForAccount((int) $s->id);
        return [...self::fact(PriceFreshnessAction::LABEL, $freshness ? $freshness->hours.' hours' : State::CouldntRead->label(),
            $freshness ? 'Older prices block new orders.' : 'Edit the price age limit before selling this account’s TLDs.', 'Prices sync daily.'),
            'edit' => true, 'buttons' => [PriceFreshnessAction::make($a, $this->reviewStamp)]];
    }
    /** Only for staff who can see costs. @return list<array> */
    private function restoreCost(Account $a): array
    {
        if (!Staff::can(Staff::COSTS)) { return []; }
        $cost = RestoreCost::read((int) $a->server_id);
        return [[...self::fact(RestoreCostAction::LABEL, MoneyDisplay::charge($cost), 'For TLDs without their own restore cost.'),
            'edit' => true, 'buttons' => [RestoreCostAction::make($a, $this->reviewStamp)]]];
    }
    /** Live sales, for staff who can activate: what activation does, its open causes, and Activate. The full summary is in its dialog. @return list<Row> */
    private function liveSales(Account $a): array
    {
        if (!LiveActivationAction::offered($a)) { return []; }
        try {
            $v = EnomLiveActivation::summary($a);
            $value = Value::fact(Fact::names(['Activate the selected Live features']), RegistrarRows::sentence(trim(substr((string) $v['text'], strlen('Activate the selected Live features.')).' New eligible orders can be sent after activation. '.implode(' ', array_map(static fn ($m): string => (string) RegistrarRows::sentence($m), (array) $v['missing'])))));
            $help = trim((string) ($v['help'] ?? ''));
        } catch (\Throwable) {
            $value = Value::state(State::CouldntRead, Reader::Staff, 'Live setup can’t be read. Reload this page, then check System checks.');$help = '';
        }
        $row = Row::make('Live sales', $value)->actions(LiveActivationAction::make($a, $this->reviewStamp))->key('live_sales');
        return [$help === '' ? $row : $row->help($help)];
    }
}
