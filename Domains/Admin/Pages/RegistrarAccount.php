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
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, Offers, Profiles};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{RegistrarPage, RegistrarRows, Sheet};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{RestoreCostAction, SettingsActions};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RestoreCost;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveActivation, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\SiteSettingMissing;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\ImportInventory;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{AccountChecklist, RegistrarFacts, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Row,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{DetailPage,Section};
use Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus,Fact,Reader,StaffTime,State};
/** One registrar account (a Domains server): its own state in the head, then Account, Balance and Sales,
 * with System checks on the rail. The rules every account shares are in Domains > Settings. Reached from the Registrars list. Each switch sits with
 * what it controls; a link that came for a switch lands on it. A cause the head used to say opens the section it concerns. */
class RegistrarAccount extends DetailPage
{
    use \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Concerns\FollowsPrices;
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
    protected function refreshPrices(): void
    {
        $this->resetContent();
        $this->status = null;
        $this->reviewStamp = \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::stamp($this->account, null);
        $this->redraw();
    }
    protected function afterActionCalled(Action $action): void
    { $this->resetContent(); $this->accountActionCalled($action); }
    protected function saleSnapshots(Account $account): ?array
    {
        return $this->sales ??= StaffCatalogue::routed()?->saleSnapshots(AccountBindings::binding($account));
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
                'test_call_refused'=>$record?->environment==='live'?'Our live Enom safety check stopped this request. Check our daily safety limits on this page.':Offers::enomTestFacts($record),default=>null});
        match($code){'refreshed'=>$toast->success(),'rate_limited'=>$toast->warning(),default=>$toast->danger()};
        $toast->send();
    }
    public function checkBalanceAction(): Action
    { return self::short(Action::make('checkBalance')->label('Check balance')->visible(fn () => RegistrarFacts::connected($this->record(), $this->status()))->action(fn () => $this->checkBalance()), 'Check'); }

    protected function sections(): array
    {
        Staff::requireView();$s = $this->server();$a = $this->record();
        if (!$a) {
            // A new server has nothing to show yet: the head's Connect account is the page. What stops connecting is a notice.
            $cause = app(StaffSettingsWrites::class)->connectionAvailable() ? []
                : [Row::notice('connection-checks', Value::state(State::NotConnected, Reader::Staff, SiteSettingMissing::registrars()->getMessage()))];
            return array_map(Section::notice(...), [...$this->notice('account'), ...$cause]);
        }
        $this->pause = ($this->status()['paused'] ?? false) ? $this->pauseNotice() : null;
        $rows = [...$this->checklist($a), 'WHOIS privacy' => self::whois($a)];
        $rows[AccountChecklist::REQUESTS]['also'] = array_filter([$this->openRequests()]);
        $pick = fn (string ...$labels) => array_values(array_filter(array_map(fn (string $label) => empty($rows[$label]['check']) ? $rows[$label] ?? null : null, $labels)));
        $balance = $this->loginMissing() || RegistrarFacts::connected($a, $this->status())
            ? Section::make('Balance', $this->rows($this->balanceRows($a)), null, 'usage')
            : null;
        if ($balance !== null && ($funds = $this->balance($a)['funds'])) { $balance = $balance->link(Sheet::go('add_funds', 'Add funds', $funds, external: true)); }
        return [
            ...array_map(Section::notice(...), [...($this->pause === null ? [] : [$this->pause]), ...$this->notice('paid-orders')]),
            Section::make('Account', [...$this->notice('account'), ...$this->rows($this->accountRows($s, $a, $pick(AccountChecklist::REQUESTS)))], null, 'account'),
            Section::make('API', $this->rows([$this->credentials($a), ...$pick('API connection'), ...$this->calls($a)]), null, 'api'),
            // WHOIS privacy and Late renewal are set once for every account, so the section links to where.
            Section::make('Sales', [...$this->notice('sales'), ...$this->rows($pick(AccountChecklist::SALES, 'TLDs for sale', 'TLD prices')), ...$this->rows($this->restoreCost($a)),
                ...$this->rows($pick('Late renewal', 'WHOIS privacy'))], null, 'sales')->link(Sheet::go('shared_settings', 'Shared rules', DomainSettings::canAccess() ? DomainSettings::getUrl() : null)),
            ...($balance === null ? [] : [$balance]),
        ];
    }
    /** No login is saved and nothing else is wrong: the credentials row asks for one, and what waits for it only says it was not read. */
    private function loginMissing(): bool { return app(AccountBindings::class)->configurationStatus($this->account) === 'credentials_missing'; }
    protected function rail(): array
    {
        $checks = $this->checks();
        return [Section::make('System checks', [RegistrarRows::checks([...$checks['failing'], ...$checks['passing']])], null, 'system_checks')];
    }
    /** On a phone the API calls row and the System checks sit far down the page, so the head links to them while one needs staff. */
    protected function head(): Head
    {
        $failing = count($this->checks()['failing']);$head = $this->accountHead();
        $waits = in_array($this->headState(), [State::SearchPaused, State::CallsPaused], true);
        if ($waits) { $head->link('API calls', '#domains-panel-content-sheet-api-row-api-calls', phone: true); }
        return $failing === 0 ? $head
            : $head->link('Review '.$failing.' '.($failing === 1 ? 'check' : 'checks'), '#content.system_checks', phone: true, beside: $waits);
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
            // A server that is off, or an account with no login, can't be set up either: its own row says so.
            $waits = $this->status()['label'] === AccountStatus::SET['not_connected'][0] && !AccountChecklist::unlisted($a);
            if ($runtime['value'] !== null || !$paused && !$waits) { $system[$runtime['value'] === null ? 'failing' : 'passing'][] = $runtime; }
            $alerts = AccountChecklist::alerts($a);$system[$alerts['tone'] === 'success' ? 'passing' : 'failing'][] = $alerts;
        }
        return $this->checks = $system;
    }
    /** What the registrar refused. The switch row says requests are paused, and the fix staff have here is Edit on the API credentials row. */
    private function pauseNotice(): Row
    {
        $status = $this->status();
        // A registrar that does not answer is checked again by itself: the notice says when, and staff have nothing to press.
        if (($next = $status['next'] ?? null) !== null) {
            return Row::noticeText('connection', Value::fact(Fact::names(['Sending is paused until '.TldFacts::registrar($this->record()->registrar_key).' responds.']), 'Next automatic check', Fact::date($next, Reader::Staff)));
        }
        return Row::noticeText('connection', Value::fact(Fact::names([$status['reason']]), $status['step']));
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
                $items[] = [$h['state'], PaidUncertainty::line($h), $h['url'] ? Sheet::go('paid_request_'.$h['server_id'], $h['label'], $h['url']) : null];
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
            if ($copy && ($r['value'] === RegistrarFacts::CALLS_UNREAD || in_array(RegistrarRows::value($r)->state, [State::CouldntRead, State::Failed, State::Paused, State::CallsPaused, State::ConnectionFailed], true))) {
                $r = [...$r, 'cause' => $r['when'] ?? null, 'help' => null, 'action' => null, 'buttons' => []];
            }
            $isSwitch = in_array($r['value'], ['On', 'Off'], true) && (!empty($r['buttons']) || $r['action'] || $r['cause']);
            $control = $isSwitch ? ($r['buttons'][0] ?? ($r['action'] ? $this->setup($r['action']) : null)) : null;
            [, $link] = RegistrarRows::line($r['cause'] ?? null, 'row');
            $row = RegistrarRows::row($r, $isSwitch ? $r['also'] ?? [] : [...$this->side($r), $link], $control !== null && $control->isVisible() ? $control : null);
            if ($r['label'] === 'Domains') { $row->named('account-domains'); }
            // Checking the balance or syncing prices calls the registrar, so the notice blocks both.
            if ($this->pause !== null && in_array($r['label'], [self::AVAILABLE, 'TLD prices'], true) && $r['buttons'][0]->isVisible()) { $row->blockedBy($this->pause); }
            if ($r['label'] === self::AVAILABLE) { $row->key('balance')->target(request()->query('review') === 'balance'); }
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
        return [$edit || !in_array($r['action'], ['probe', 'configure'], true) ? Sheet::edit($this->setup($r['action']), $r['label'])
            : self::short($this->setup($r['action']), $r['action'] === 'probe' ? 'Test' : null)];
    }
    private function setup(string $name): Action { return SettingsActions::setup($this->account, $this->reviewStamp, $name); }
    /** A row's button says one word, since its row names the rest. Screen readers hear the action's own label. */
    private static function short(Action $action, ?string $word): Action
    { return $word === null ? Sheet::button($action) : Sheet::button($action->extraAttributes(['aria-label' => $action->getLabel()], merge: true)->label($word)); }
    /** The balance row, under the Balance heading. */
    private const AVAILABLE = 'Available';
    /** A value with no fix of its own. */
    private static function fact(string $label, ?string $value, string|Htmlable|null $cause = null, ?string $help = null): array
    { return ['label' => $label, 'value' => $value, 'tone' => null, 'cause' => $cause, 'action' => null, 'help' => $help]; }
    private static function whois(Account $a): array
    {
        return self::fact('WHOIS privacy',SiteRules::PRIVACY[SiteRules::privacy($a->registrar_key)]);
    }
    /** Enom names its API user. NameSilo has none, and no part of a key is ever shown. */
    private function credentials(Account $a): array
    {
        // Not set only with none saved. A saved login that was refused, or whose user we can't name, still reads as saved.
        $value = match (true) {
            !app(AccountBindings::class)->credentialsSaved($this->account) => null,
            Accounts::usesApiUser($a->registrar_key) => RegistrarFacts::apiUser($a) ?? 'Identity unverified',
            default => 'Key saved',
        };
        // Edit stays beside them in every state, unless this site is off or a copy of another.
        return [...self::fact('API credentials', $value), 'edit' => true, 'action' => $this->editsLogin() ? 'configure' : null];
    }
    private function accountRows(Server $s, Account $a, array $requests): array
    {
        $rows = [];
        if ($a->environment === 'live') {
            try { $fingerprint = AccountBindings::binding($a)->fingerprint; } catch (\Throwable) { $fingerprint = null; }
            // It goes into the site's list of Live accounts (SiteSettingMissing).
            $copy = $fingerprint === null ? [] : [Sheet::button(Action::make('copy_live_account_id')->label('Copy'))
                ->extraAttributes(['data-copy' => e($fingerprint)])
                ->alpineClickHandler('window.navigator.clipboard.writeText($el.dataset.copy)')];
            $rows[] = [...self::fact('Live account ID', $fingerprint), 'mono' => true, 'buttons' => $copy];
        }
        try { $domains = DomainResource::getUrl('index', ['filters' => ['server_id' => ['value' => (string) $s->id]]]); } catch (\Throwable) { $domains = null; }
        $count = Domain::where('server_id', $s->id)->count();
        $buttons = $count === 0 ? [] : [self::named(Sheet::go('view_domains', 'View', $domains), 'View domains')];
        $value = $count.' in the shop';
        $when = null;
        if ($domains !== null && Staff::can(Staff::ADOPT_PREVIEW)) {
            $check = ImportInventory::lastCheck($a);
            $left = $check['count'] ?? null;
            if ($left !== null) {
                $value .= $left ? ' · '.$left.' to import' : ($check['blocked'] ? ' · '.$check['blocked'].' blocked' : ' · Nothing to import');
                $when = 'Checked '.StaffTime::at($check['at']).'.';
            } else {
                $when = $check ? "Couldn't check for imports." : 'Imports haven’t been checked yet.';
            }
            $buttons[] = Sheet::go('adopt', 'Import domains', DomainResource::getUrl('adopt', ['account'=>$s->id]));
        }
        return [...$rows, [...self::fact('Domains', $value, $when), 'buttons' => $buttons], ...$requests];
    }
    private function balanceRows(Account $a): array
    {
        $b = $this->balance($a);
        if ($this->loginMissing()) { $b = [...$b, 'value' => null, 'cause' => null, 'attempted' => null, 'missing' => State::NotReadYet]; }
        $attempt = $b['value'] === null && $b['attempted'] && $this->pause === null ? 'Last attempt '.StaffTime::at($b['attempted']).'.' : null;
        $cause = $b['cause'] === RegistrarBalances::FAILED ? null : $b['cause'];
        $checked = $b['value'] === null ? (trim($cause.' '.$attempt) ?: null) : 'Checked '.StaffTime::at($b['checked']).'.';
        return [
            [...self::fact(self::AVAILABLE, $b['value'], $checked), 'when' => $attempt, 'state' => $b['low'] ? State::LowBalance : $b['missing'], 'quiet' => $this->pause !== null && !$b['low'], 'buttons' => [$this->checkBalanceAction()]],
            self::fact('Renewal costs', $b['due'], RegistrarFacts::dueLine(RegistrarFacts::dueGap($a, $b)) ?? 'Next 30 days plus unsent renewals'),
        ];
    }
    /** Today's calls with their limits, and for NameSilo the breakdown. A paused row opens the limits at the one that stopped it. @return list<array> */
    private function calls(Account $a): array
    {
        if (!($calls = RegistrarFacts::calls($a))) { return []; }
        if ($calls['value'] === RegistrarFacts::CALLS_UNREAD && $this->loginMissing()) { return [[...self::fact('API calls', null), 'state' => State::NotReadYet]]; }
        // An unlisted Live account has no limits to read, and Site setup says so.
        if ($calls['value'] === RegistrarFacts::CALLS_UNREAD && AccountChecklist::unlisted($a)) { $calls['sub'] = null; }
        $row = [...self::fact('API calls', $calls['value'], $calls['sub'], $calls['help']), 'tone' => $calls['tone'], 'state' => $calls['state']];
        $editable = Profiles::of($a->registrar_key)?->editableCallLimits;
        $edit = $this->limits('API calls', match (true) { $calls['state'] === State::SearchPaused => 'search', $editable && $calls['state'] === State::CallsPaused => 'day', default => null });
        if ($editable) {
            $minute = RegistrarFacts::minute($a); $waited = $minute['waited'] ?? null;
            return [[...$row, 'buttons' => [$edit]], ...($minute === null ? [] : [[...self::fact('Calls this minute', $minute['value'], $waited),
                'buttons' => [$this->limits('Calls this minute', $waited === null ? null : 'minute', 'minute')]]])];
        }
        return [[...$row, 'buttons' => [self::short(Action::make('api_calls')->label('View calls')->modalWidth('md')
            ->modalHeading('API calls, today (UTC)')
            ->modalContent(function () {
                Staff::requireView();
                return view('domains::admin.api-calls', ['calls'=>RegistrarFacts::nameSiloCalls($this->record())]);
            })
            ->modalSubmitAction(false)->modalCancelActionLabel('Close'), 'View'), $edit]]];
    }
    /** Edit call limits, opened at $at. $reached is the limit that stopped calls, which the button then offers to raise. */
    private function limits(string $row, ?string $reached, ?string $at = null): Action
    {
        $edit = SettingsActions::setup($this->account, $this->reviewStamp, 'call_limits', $reached ?? $at);
        return $reached === null ? Sheet::edit($edit, $row) : self::named(Sheet::button($edit->label('Raise limit')), 'Raise limit: '.$row);
    }
    /** The switch row's count of open requests, a button to exactly those rows of the list. Null with none open. */
    private function openRequests(): ?Action
    {
        $open = RegistrarFacts::requests($this->account)['open'];
        return $open === 0 ? null : self::named(Sheet::go('view_requests', $open.' open', RegistrarFacts::requestsUrl($this->account, RegistrarFacts::OPEN_REQUESTS)),
            $open.' open registrar '.($open === 1 ? 'request' : 'requests'));
    }
    private static function named(Action $action, string $name): Action { return $action->extraAttributes(['aria-label' => $name], merge: true); }
    /** Only for staff who can see costs. @return list<array> */
    private function restoreCost(Account $a): array
    {
        if (!Staff::can(Staff::COSTS)) { return []; }
        $cost = RestoreCost::read((int) $a->server_id);
        return [[...self::fact(RestoreCostAction::LABEL, MoneyDisplay::charge($cost), 'For TLDs without their own restore cost.'),
            'edit' => true, 'buttons' => [RestoreCostAction::make($a, $this->reviewStamp)]]];
    }
}
