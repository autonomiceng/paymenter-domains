<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Navigation\NavigationItem;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{RegistrarAccount, RegistrarHistory, RegistrarSetup};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head, Row, Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Section;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus, Reader, State};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveActivation;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts, StaffSettingsReview};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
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

    /** The account and its own state only: Active, Requests off, Not connected or Connection failed, or what a used-up daily limit stopped.
     * A sale problem is a notice, never the head. */
    protected function head(): Head
    {
        $a = $this->record();
        $head = Head::make((string) $this->server()->name, Reader::Staff)->tag($a !== null && DemoData::is($a), false)->state($this->headState(), 'registrar-'.$this->account);
        // The registrar and the mode in one badge, always: an account's name may say neither.
        return $a === null ? $head : $head->badge(TldFacts::registrar($a->registrar_key).', '.RegistrarFacts::mode($a), RegistrarFacts::MODE_HELP);
    }
    private function headState(): State
    {
        $state = RegistrarFacts::state($this->status());
        return $state === State::NotForSale ? RegistrarFacts::state(RegistrarFacts::waiting($this->record()) ?? AccountStatus::for('matched')) : $state;
    }
    /** Why an account that takes new sales sells no TLD. It stays on the page while the head says that every call waits. */
    protected function unsold(): ?string
    {
        $status = $this->status();$a = $this->record();
        return match (RegistrarFacts::state($status)) {
            State::NotForSale => $status['reason'],
            State::CallsPaused => $a !== null && Accounts::salesStop($a) === null ? RegistrarFacts::notSelling($a, $this->saleSnapshots(...)) : null,
            default => null,
        };
    }
    /** Why a connected account sells nothing, then the hold on its paid orders. */
    protected function notices(): array
    {
        $unsold = $this->unsold();$sections = [];
        // The head says every other state, and its reason.
        if ($unsold !== null && $unsold !== RegistrarFacts::NOTHING_SELECTED) {
            $sections[] = Section::make('Account', [Row::notice('registrar-status', Value::state(State::NotForSale, Reader::Staff, $unsold))], null, 'account');
        }
        $holds = array_map(fn (array $h): Row => Row::notice('paid-'.$h['server_id'], Value::state($h['state'], Reader::Staff, PaidUncertainty::line($h)),
            $h['url'] ? Sheet::go('paid_request_'.$h['server_id'], $h['label'], $h['url']) : null), PaidUncertainty::holds($this->account));
        return $holds === [] ? $sections : [...$sections, Section::make('Paid orders', $holds, null, 'paid-orders')];
    }
    protected function actions(): array
    {
        $id = $this->account;$a = $this->record();$setup = fn (string $name) => SettingsActions::setup($id, $this->reviewStamp, $name);
        // A connected account's API credentials row has its own Edit.
        return $a ? [] : [$setup('configure')];
    }
    /** A site that is off or a copy of another allows no edit of the API credentials. */
    protected function editsLogin(): bool
    {
        $status = $this->status();$a = $this->record();
        return ($a === null || LiveActivation::copyOf($a) === null) && (!($status['paused'] ?? false) || $status['act']);
    }
    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);
        // Writers load their own models. Rebuild the page so the next change needs no reload.
        $this->status = null;$this->reviewStamp = StaffSettingsReview::stamp($this->account, null);
        $this->redraw();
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
