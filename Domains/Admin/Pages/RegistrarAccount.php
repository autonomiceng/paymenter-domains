<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Pages;

use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Panel;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{RegistrarPage, RegistrarRows, Sheet};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{RestoreCostAction, SettingsActions};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RestoreCost;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveActivation, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{AccountChecklist, RegistrarFacts, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Row,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{DetailPage,Section};
use Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Tld};
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus,Fact,Plain,Reader,StaffTime,State};
/** One registrar account (a Domains server): its own state in the head, then Account, Balance, Sales and
 * Renewals and changes, with System checks on the rail. The rules every account shares are in Domains > Settings. Reached from the Registrars list. Each switch sits with
 * what it controls; a link that came for a switch lands on it. A cause the head used to say opens the section it concerns. */
class RegistrarAccount extends DetailPage
{
    use RegistrarPage { mount as private openAccount; afterActionCalled as private accountActionCalled; head as private accountHead; }
    public const BALANCE_UNCHECKED='Couldn’t check balance';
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
        return $this->checklist ??= array_column(AccountChecklist::setup($account, $this->status(), sales: fn () => $this->saleSnapshots($account)), null, 'label');
    }
    private function balance(Account $account): array { return $this->balance ??= RegistrarFacts::balance($account, $this->status()); }
    public function checkBalance(): void
    {
        $server=$this->account;$code=app(RegistrarBalances::class)->refresh($server);$record=Account::where('server_id',$server)->first();
        $toast=Notification::make()->title(match($code){'refreshed'=>'Balance updated','rate_limited'=>'Wait a minute before checking again.',default=>self::BALANCE_UNCHECKED})
            ->body(match($code){'configuration_unavailable'=>'Check the account settings in the System checks.',
                'not_answering'=>$this->status()['reason'],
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
        $rows[AccountChecklist::REQUESTS]['also'] = [$this->openRequests()];
        $pick = fn (string ...$labels) => array_values(array_filter(array_map(fn (string $label) => empty($rows[$label]['check']) ? $rows[$label] ?? null : null, $labels)));
        $balance = RegistrarFacts::connected($a, $this->status())
            ? Section::make('Balance', $this->rows($this->balanceRows($a)), null, 'usage')
            : null;
        if ($balance !== null && ($funds = $this->balance($a)['funds'])) { $balance = $balance->link(Sheet::link('add_funds', 'Add funds', $funds, external: true)); }
        return [
            ...array_map(Section::notice(...), [...($this->pause === null ? [] : [$this->pause]), ...$this->notice('paid-orders')]),
            Section::make('Account', [...$this->notice('account'), ...$this->rows([...array_slice($account = $this->accountRows($a), 0, 2), ...$pick(AccountChecklist::REQUESTS), ...array_slice($account, 2), ...$pick('API connection'), ...$this->activityRows($s, $a), $this->sharedSettings()])], null, 'account'),
            ...($balance === null ? [] : [$balance]),
            Section::make('Sales', [...$this->notice('sales'), ...$this->rows($pick(AccountChecklist::TRANSFER_LABEL, 'TLDs for sale', 'TLD prices')), ...$this->rows($this->restoreCost($a)),
                ...$this->rows($pick('WHOIS privacy'))], null, 'sales'),
            Section::make('Renewals and changes', $this->rows($pick('Renewals', 'Late renewal', 'DNS, nameservers and contacts')), null, 'renewal'),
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
            array_push($system['failing'], ...array_values(array_filter($this->checklist($a), static fn (array $row): bool => $row['check'] ?? false)));
            if (($terms = AccountChecklist::terms($a)) !== null) { $system['failing'][] = $terms; }
            $runtime = AccountChecklist::runtime($a);
            if ($runtime['value'] !== null || !$paused) { $system[$runtime['value'] === null ? 'failing' : 'passing'][] = $runtime; }
            $alerts = AccountChecklist::alerts($a);$system[$alerts['tone'] === 'success' ? 'passing' : 'failing'][] = $alerts;
        }
        return $this->checks = $system;
    }
    /** Cause and effect in one line, with the one fix staff have here. */
    private function pauseNotice(): Row
    {
        $status = $this->status();
        // A registrar that does not answer is checked again by itself: the notice says when, and staff have nothing to press.
        if (($next = $status['next'] ?? null) !== null) {
            return Row::noticeText('connection', Value::fact(Fact::names(['Sending is paused until '.TldFacts::registrar($this->record()->registrar_key).' responds.']), 'Next automatic check', Fact::date($next, Reader::Staff)));
        }
        $url = RegistrarFacts::requestsUrl($this->account, RegistrarFacts::OPEN_REQUESTS);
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
            // The switch row says what Off means. Only the demo's own pause has a cause to add.
            if ($label === AccountStatus::SET['orders_paused'][0] && $a && DemoData::paused($a)) { $items[] = [State::Stopped, $status['reason'], null]; }
            // With nothing selected the TLDs for sale row already asks staff to choose.
            if ($label === AccountStatus::SET['not_selling'][0] && $status['reason'] !== null && $a && $this->checklist($a)['TLDs for sale']['selected']) {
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
        $out = [];$copy = ($a = $this->record()) !== null && LiveActivation::copyOf($a) !== null;
        foreach ($rows as $r) {
            // On a copy of another site the switch row says whose copy it is and Site setup where to go. A row the copy stops keeps its word and its time, with nothing to press.
            if ($copy && in_array(RegistrarRows::value($r)->state, [State::CouldntRead, State::Failed, State::Paused, State::ConnectionFailed], true)) {
                $r = [...$r, 'cause' => $r['when'] ?? null, 'help' => null, 'action' => null, 'buttons' => []];
            }
            $isSwitch = in_array($r['value'], ['On', 'Off'], true) && (!empty($r['buttons']) || $r['action'] || $r['cause']);
            $control = $isSwitch ? ($r['buttons'][0] ?? ($r['action'] ? $this->setup($r['action']) : null)) : null;
            [, $link] = RegistrarRows::line($r['cause'] ?? null, 'row');
            $row = RegistrarRows::row($r, $isSwitch ? $r['also'] ?? [] : [...$this->side($r), $link], $control !== null && $control->isVisible() ? $control : null);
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
    /** Where the rules every account shares are kept. */
    private function sharedSettings(): array
    { return [...self::fact('Shared rules', 'Prices, orders, privacy, renewals and DNS'), 'buttons' => [Sheet::link('shared_settings', 'View rules', DomainSettings::canAccess() ? DomainSettings::getUrl() : null)]]; }
    private static function whois(Account $a): array
    {
        return self::fact('WHOIS privacy',SiteRules::PRIVACY[SiteRules::privacy($a->registrar_key)]);
    }
    private function accountRows(Account $a): array
    {
        $rows = [self::fact('Registrar', TldFacts::registrar($a->registrar_key)), self::fact('Mode', RegistrarFacts::mode($a), null, RegistrarFacts::MODE_HELP)];
        if (Accounts::usesApiUser($a->registrar_key)) {
            $user = RegistrarFacts::apiUser($a);
            // A user we can't read keeps Edit beside it, unless this site is off.
            $rows[] = [...self::fact('API user', $user, $user === null && $this->pause === null ? 'Identity not verified yet.' : null), 'mono' => true, 'edit' => true,
                'action' => $this->editsLogin() || $user === null && ($this->status()['act'] ?? false) ? 'configure' : null,
                ...($this->pause === null ? [] : ['state' => $user === null ? State::CouldntRead : null, 'quiet' => true])];
        }
        if ($a->environment === 'live') {
            try { $fingerprint = AccountBindings::binding($a)->fingerprint; } catch (\Throwable) { $fingerprint = null; }
            // The site admin copies it into the site's list of Live accounts.
            $copy = $fingerprint === null ? [] : [Action::make('copy_live_account_id')->label('Copy')->link()->size('sm')
                ->extraAttributes(['data-copy' => e($fingerprint)])
                ->alpineClickHandler('window.navigator.clipboard.writeText($el.dataset.copy)')];
            $rows[] = [...self::fact('Live account ID', $fingerprint), 'mono' => true, 'buttons' => $copy];
        }
        return $rows;
    }
    private function balanceRows(Account $a): array
    {
        $b = $this->balance($a);
        $attempt = $b['value'] === null && $b['attempted'] && $this->pause === null ? 'Last attempt '.StaffTime::at($b['attempted']).'.' : null;
        $cause = $b['cause'] === RegistrarBalances::RECHECK ? null : $b['cause'];
        $checked = $b['value'] === null ? (trim($cause.' '.$attempt) ?: null) : 'Checked '.StaffTime::at($b['checked']).'.';
        return [
            [...self::fact('Balance', $b['value'], $checked), 'when' => $attempt, 'state' => $b['low'] ? State::LowBalance : $b['missing'], 'quiet' => $this->pause !== null && !$b['low'], 'buttons' => [$this->checkBalanceAction()]],
            self::fact('Renewal costs', $b['due'], RegistrarFacts::dueLine(RegistrarFacts::dueGap($a, $b)) ?? 'Next 30 days and all unsent renewal requests'),
        ];
    }
    private function activityRows(Server $s, Account $a): array
    {
        $rows = [];
        $calls = RegistrarFacts::calls($a);
        // An unlisted Live account has no limits to read, and Site setup says so.
        if ($calls && $calls['value'] === null && AccountChecklist::unlisted($a)) { $calls['sub'] = null; }
        if ($calls && $a->registrar_key === 'namesilo') {
            $breakdown = Sheet::button(Action::make('api_calls')->label('View calls')->modalWidth('md')
                ->modalHeading('API calls, today (UTC)')
                ->modalContent(function () {
                    Staff::requireView();
                    return view('domains::admin.api-calls', ['calls'=>RegistrarFacts::nameSiloCalls($this->record())]);
                })
                ->modalSubmitAction(false)->modalCancelActionLabel('Close'));
            $rows[] = [...self::fact('API calls', $calls['value'], $calls['sub'], $calls['help']), 'tone'=>$calls['tone'], 'state'=>$calls['state'], 'buttons'=>[$breakdown]];
        } elseif ($calls) { $rows[] = [...self::fact('API calls', $calls['value'], $calls['sub'], $calls['help']), 'tone' => $calls['tone'], 'state' => $calls['state'], 'edit' => true, 'buttons' => [$this->setup('call_limits')]]; }
        try { $domains = DomainResource::getUrl('index', ['filters' => ['server_id' => ['value' => (string) $s->id]]]); } catch (\Throwable) { $domains = null; }
        $rows[] = [...self::fact('Domains', (string) Domain::where('server_id', $s->id)->count()), 'buttons' => [Sheet::link('view_domains', 'View domains', $domains)]];
        return $rows;
    }
    /** The switch row's count of open requests, linked to exactly those rows of the list. */
    private function openRequests(): Action
    {
        $open = RegistrarFacts::requests($this->account)['open'];
        return Sheet::link('view_requests', $open.' open', RegistrarFacts::requestsUrl($this->account, RegistrarFacts::OPEN_REQUESTS))
            ->extraAttributes(['aria-label' => $open.' open registrar '.($open === 1 ? 'request' : 'requests')]);
    }
    /** Only for staff who can see costs. @return list<array> */
    private function restoreCost(Account $a): array
    {
        if (!Staff::can(Staff::COSTS)) { return []; }
        $cost = RestoreCost::read((int) $a->server_id);
        return [[...self::fact(RestoreCostAction::LABEL, MoneyDisplay::charge($cost), 'For TLDs without their own restore cost.'),
            'edit' => true, 'buttons' => [RestoreCostAction::make($a, $this->reviewStamp)]]];
    }
}
