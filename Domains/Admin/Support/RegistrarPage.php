<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Navigation\NavigationItem;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{RegistrarAccount, RegistrarHistory, RegistrarSetup};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head, Row, Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Section;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus, Reader, State};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveActivation;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts, StaffSettingsReview};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Staff\Access\{AccountPageReads, Staff};
/** What a registrar account's tabs share: the head with the account's own state, the setup actions, the tabs, and the
 * notices that say why the account is not simply Active. Data only; the page types draw it. */
trait RegistrarPage
{
    #[Locked] public int $account = 0;
    /** The settings revision this page shows; the setup actions refuse a stale one. */
    public string $reviewStamp = '';
    private ?array $status = null;

    public function mount(int $account): void
    {
        Staff::requireView();
        abort_unless(Server::where('extension', 'Domains')->whereKey($account)->exists(), 404);
        $this->account = $account; $this->reviewStamp = StaffSettingsReview::stamp($account, null);
        // The Domain alerts row counts by the badge's rule, so the badge is refreshed here too.
        NavigationCount::forget('domains');
    }
    protected function server(): Server { return AccountPageReads::get(__METHOD__, $this->account, fn () => Server::where('extension', 'Domains')->findOrFail($this->account)); }
    private function record(): ?Account { return AccountPageReads::get(__METHOD__, $this->account, fn () => RegistrarFacts::account($this->account)); }
    /** @return array{label:string,tone:string,reason:?string} */
    private function status(): array
    {
        return $this->status ??= RegistrarFacts::status($this->server(), $this->record(), $this->saleSnapshots(...));
    }
    /** Overview supplies its request's sales snapshot. Other tabs read only what their status needs. */
    protected function saleSnapshots(Account $account): ?array { return null; }

    /** The account and its own state only: Active, Requests off, Not connected or Connection failed. A sale problem
     * is a notice, never the head. */
    protected function head(): Head
    {
        $a = $this->record();
        return Head::make((string) $this->server()->name, Reader::Staff)->tag($a !== null && DemoData::is($a), $a !== null && RegistrarFacts::mode($a) === 'Test')
            ->state(self::headState($this->status()['label']), 'registrar-'.$this->account);
    }
    private static function headState(string $label): State
    {
        return match ($label) {
            AccountStatus::SET['orders_paused'][0] => State::OrdersPaused, AccountStatus::SET['not_connected'][0] => State::NotConnected,
            AccountStatus::SET['connection_failed'][0] => State::ConnectionFailed, default => State::Active,
        };
    }
    /** Why the account is not simply Active, then the hold on its paid orders: the cause staff read first, said once. */
    protected function notices(): array
    {
        $status = $this->status();$sections = [];$a = $this->record();
        // The head already says requests are off. Only the demo's own pause has a cause to add. With no TLD selected the Sales rows ask staff to choose.
        $state = match ($status['label']) {
            AccountStatus::SET['orders_paused'][0] => $a !== null && DemoData::paused($a) ? State::OrdersPaused : null, AccountStatus::SET['not_connected'][0] => State::NotConnected,
            AccountStatus::SET['connection_failed'][0] => State::ConnectionFailed, AccountStatus::SET['not_selling'][0] => $status['reason'] === RegistrarFacts::NOTHING_SELECTED ? null : State::NotForSale, default => null,
        };
        if ($state !== null && $status['reason'] !== null) { $sections[] = Section::make('Account', [Row::notice('registrar-status', Value::state($state, Reader::Staff, $status['reason']))], null, 'account'); }
        $holds = array_map(fn (array $h): Row => Row::notice('paid-'.$h['server_id'], Value::state($h['state'], Reader::Staff, PaidUncertainty::line($h)),
            $h['url'] ? Sheet::link('paid_request_'.$h['server_id'], $h['label'], $h['url']) : null), PaidUncertainty::holds($this->account));
        return $holds === [] ? $sections : [...$sections, Section::make('Paid orders', $holds, null, 'paid-orders')];
    }
    protected function actions(): array
    {
        $id = $this->account;$a = $this->record();$setup = fn (string $name) => SettingsActions::setup($id, $this->reviewStamp, $name);
        if (!$a) { return [$setup('configure'), $setup('enroll_sandbox')]; }
        // The API user row has its own Edit. The status is asked while the page is drawn, when its reads are shared.
        return [...(Accounts::usesApiUser($a->registrar_key) ? [] : [Sheet::more([$setup('configure')->hidden(fn () => !$this->editsLogin())])])];
    }
    /** The connection notice has Edit API credentials when that is the fix, and a site that is off or a copy of another allows no edit. Otherwise the page keeps its own. */
    protected function editsLogin(): bool
    {
        $status = $this->status();$a = $this->record();
        return ($a === null || LiveActivation::copyOf($a) === null) && (!($status['paused'] ?? false) || $status['act'] && $status['step'] !== null);
    }
    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);
        // Writers load their own models. Rebuild the page so the next change needs no reload.
        $this->status = null;$this->reviewStamp = StaffSettingsReview::stamp($this->account, null);
        unset($this->cachedSchemas['content']);$this->cachedActions = [];$this->cachedHeaderActions = [];
        $this->cacheInteractsWithHeaderActions();$this->forceRender();
    }
    /** @return list<NavigationItem> */
    public function getSubNavigation(): array
    {
        $id = ['account' => $this->account];$history = $this instanceof RegistrarHistory;
        try { $url = RegistrarHistory::getUrl($id); } catch (\Throwable) { return []; }
        return [NavigationItem::make('Overview')->url(RegistrarAccount::getUrl($id))->isActiveWhen(fn () => !$history),
            NavigationItem::make('History')->url($url)->isActiveWhen(fn () => $history)->visible(RegistrarHistory::canAccess())];
    }
    public function getBreadcrumbs(): array { return [RegistrarSetup::getUrl() => 'Registrars', (string) $this->server()->name]; }
}
