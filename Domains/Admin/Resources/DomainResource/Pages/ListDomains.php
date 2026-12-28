<?php
// Adapted from Enom 444f31c ListDomains; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\{Admin\Resources\DomainResource, Registrars\Dispatch\Accounts, Renewal\BillingCalendar};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{NavigationCount, Sheet, StaffTabs};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{OperationQueries, PaidUncertainty};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{
    DomainDecisions, DomainNotices, DomainQueries, StaffDomainInputs, StaffDomainSync,
};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head, Row, Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{Column, Filter, RecordListPage, Section};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Missing, Plain, Reader, State};
/** Domains > Domains, a List page: every domain with its status, next step, customer, expiry, renewal and registrar. */
class ListDomains extends RecordListPage
{
    protected const PAGE_CLASSES = [...parent::PAGE_CLASSES, 'domains-holdings-list'];
    protected static string $resource = DomainResource::class;
    /** One read of the Orders switches per request: the Status filter and every row's status use it, so they agree even if a
     * switch changes meanwhile. Protected, so never part of the Livewire snapshot. */
    protected ?array $orders = null;
    /** Renewal stops and sync state for the visible page, keyed by domain id: one batch of reads per page. */
    protected ?\WeakMap $rows = null;
    /** The list's Open alerts filter and the menu count name the same domains; opening the list refreshes the count. */
    public function mount(): void { parent::mount(); NavigationCount::forget('domains'); }
    public function getBreadcrumbs(): array { return []; }
    public function getSubNavigation(): array { return StaffTabs::domains('Domains'); }
    protected function head(): Head { return Head::make('Domains', Reader::Staff); }
    protected function actions(): array
    { return Staff::can(Staff::ADOPT_PREVIEW) ? [Sheet::go('adopt','Import domains',DomainResource::getUrl('adopt'))] : []; }
    /** Each held registrar account says what its paid orders wait for, with its request. A section starts with its one
     * notice, so each account gets its own section. */
    protected function notices(): array
    {
        return array_map(static fn (array $h): Section => Section::make('Paid orders on '.$h['name'], [Row::notice('paid-'.$h['server_id'],
            Value::state($h['state'], Reader::Staff, PaidUncertainty::line($h)),
            $h['url'] ? Sheet::link('paid_request_'.$h['server_id'], $h['label'], $h['url']) : null)], null, 'paid-orders-'.$h['server_id']), PaidUncertainty::holds(null, $this->orders()));
    }
    protected function query(): Builder
    {
        $query = parent::query()->with(['server:id,name', 'latestAcquisition' => fn ($q) => $q->withAcquisitionStep()->with('invoice:id,status')->chaperone('domain')]);
        return Staff::canViewCustomers() ? $query->with('user:id,first_name,last_name,email') : $query;
    }
    protected function columns(): array
    {
        $customer = Column::text('customer', 'Customer', fn (Domain $d): ?string => Staff::customer($d)[0])->person();
        if (Staff::canViewCustomers()) { $customer->searchable(self::customerSearch(...)); }
        return [
            Column::domain('domain', 'Domain')->searchable()->sortable(),
            $customer,
            Column::value('status', 'Status', fn (Domain $d): Value => Value::state(DomainDecisions::state($this->status($d)), Reader::Staff, null, 'domain-'.$d->id)),
            Column::note('note', 'Note', fn (Domain $d): ?string => $this->note($d)['text'])->inPlace()->actWhen(fn (Domain $d): bool => $this->note($d)['act'])->names(fn (Domain $d): ?int => $this->status($d)['request'] ?? null)->link(fn (Domain $d): ?string => DomainNotices::requestUrl($this->status($d))),
            Column::value('provider_expires_at', 'Expires', fn (Domain $d): ?Value => $this->expires($d))
                ->sortable(fn (Builder $query, string $direction): Builder => $query->orderBy('provider_expires_at', $direction)),
            Column::value('auto_renew', 'Auto-renew', fn (Domain $d): ?Value => $this->renewal($d)),
            Column::value('server_id', 'Registrar', fn (Domain $d): Value => $d->server
                ? Value::fact(Fact::names([$d->server->name.' #'.$d->server_id]), Accounts::displayName($d->registrar_key))
                : Value::state(State::NotConnected, Reader::Staff, DomainDecisions::NO_ACCOUNT))->optional(),
        ];
    }
    protected function filters(): array
    {
        $accounts = Staff::can() ? \App\Models\Server::whereIn('id', Account::query()->pluck('server_id'))->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->mapWithKeys(fn ($server) => [$server->id => $server->name.' #'.$server->id])->all() : [];
        return [
            Filter::select('price_mode', 'Domain funding', ['standard' => 'Standard', 'complimentary' => ComplimentaryAccounts::LABEL]),
            Filter::select('status', 'Status', DomainResource::statusOptions())->multiple()->query(fn (Builder $query, array $data): Builder => DomainQueries::status($query, $data['values'] ?? [], $this->orders())),
            Filter::select('server_id', 'Registrar account', $accounts),
            Filter::select('expiring', 'Expires within', ['7' => '7 days', '30' => '30 days', '60' => '60 days', '90' => '90 days'])->query(function (Builder $query, array $data): Builder {
                $days = (int) ($data['value'] ?? 0);
                if (!in_array($days, [7, 30, 60, 90], true)) { return $query; }
                $today = CarbonImmutable::today();
                return $query->whereDate('provider_expires_at', '>=', $today->format('Y-m-d'))
                    ->whereDate('provider_expires_at', '<=', BillingCalendar::shift($today, $days));
            }),
            // The account page's Domain alerts row links here with this filter and the account.
            Filter::toggle('alerts', 'Open alerts', fn (Builder $query): Builder => DomainQueries::alerting($query)),
        ];
    }
    protected function defaultSort(): ?array { return ['domain', 'asc']; }
    protected function searchLabel(): ?string { return Staff::canViewCustomers() ? 'Search domain or customer' : 'Search domain'; }
    protected function emptyLine(): array { return ['No domains yet', 'No domains match']; }
    private function orders(): array { return $this->orders ??= OperationQueries::ordersOffAccounts(); }
    /** The Orders switches are read at boot or when Filament builds the notices earlier, so a switch that changes
     * while the page is built can't split the notices, filter and rows. */
    public function boot(): void { $this->orders(); }
    public function rendering(): void
    {
        parent::rendering();
        // The next step belongs under the status on narrow screens.
        $this->getTable()->getColumn('status')->description(function (Domain $record): ?HtmlString {
            $owner=$this->note($record)['owner'];
            return $owner ? new HtmlString('<span class="domains-owner-step">'.implode('<br>',array_map('e',$owner)).'</span>') : null;
        });
        $this->getTable()->getColumn('note')->extraAttributes(['class'=>'domains-note-two'],merge:true)->formatStateUsing(function(?string $state,Domain $record) {
            $suspected=self::suspected($record);
            if ($suspected===null) { return DomainDecisions::UNREADABLE; }
            if (!$suspected) {
                ['owner'=>$owner,'task'=>$task,'next'=>$next]=$this->note($record);
                if (!$owner && $next===null) { return $task; }
                if ($owner && !$task && $next===null) { return new HtmlString('<span class="domains-owner-only">'.e($state).'</span>'); }
                $prefix=$owner ? '<span data-domains-wide>'.e(implode(' · ',$owner)).($task?' · ':'').'</span>' : '';
                $when=$next===null?'':'. '.view('domains::components.panel.fact',['fact'=>Fact::next($next,'Next check')])->render();
                return new HtmlString($prefix.e($task).$when);
            }
            $cause=DomainDecisions::alertCause('departure_review',$record);$delayed=\Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks::attention($record,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp())['state']==='delayed';
            return new \Illuminate\Support\HtmlString(($delayed?Value::state(State::Delayed,Reader::Staff,'Check the departure. Expires '.(Fact::day($record->provider_expires_at)?->text??'unknown').'.'):Value::fact(Fact::entered($cause)))->toHtml());
        });
    }
    /** Every word has to match the customer's name or email, so a full name finds them. */
    private static function customerSearch(Builder $query, string $search): Builder
    {
        return $query->whereHas('user', function (Builder $user) use ($search): void {
            foreach (preg_split('/\s+/', trim($search), flags: PREG_SPLIT_NO_EMPTY) as $word) {
                $user->where(fn (Builder $q) => $q->where('first_name', 'like', "%$word%")->orWhere('last_name', 'like', "%$word%")->orWhere('email', 'like', "%$word%"));
            }
        });
    }
    /** Several cells show each row's status and Note, so both are decided once per row (row()). */
    private function status(Domain $d): array { return $this->row($d)['status']; }
    private function note(Domain $d): array { return $this->row($d)['note']; }
    /** A registered domain without a saved expiry reads Not read yet or Couldn't read, on one line: why is on the domain page. */
    private function expires(Domain $d): ?Value
    {
        if (($day = Fact::day($d->provider_expires_at)) !== null) { return Value::fact($day); }
        if (!DomainDecisions::registered($d)) { return null; }
        $cause = StaffDomainSync::unread($d, $this->row($d)['sync'], $this->row($d)['read']);
        return Value::state(Missing::needsNothing($cause) ? State::NotReadYet : State::CouldntRead, Reader::Staff);
    }
    /** Whether the domain may have left the registrar account, or null when its saved registrar data can't be read: one such row must not close the list. */
    private static function suspected(Domain $d): ?bool
    { try { return \Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks::suspected($d); } catch (\Illuminate\Contracts\Encryption\DecryptException) { return null; } }
    /** Renewal applies until the domain has ended, so pending and under-review rows show it too. A pending import bills nothing until import. */
    private function renewal(Domain $d): ?Value
    {
        if (DomainDecisions::ended($d)) { return null; }
        $suspected = self::suspected($d);
        if ($suspected) { return Value::state(State::Paused,Reader::Staff); }
        $row = $this->row($d);
        if ($suspected === null || $row['off'] === null) { return Value::state(State::CouldntRead, Reader::Staff); }
        if (!$d->adoptionPending() && !$row['off']) { return $row['accountOff'] ? Value::state(State::Paused, Reader::Staff) : Value::plain(Plain::On); }
        // Why it is off (the account's switch, or a pending import) is on the domain page.
        return Value::plain(Plain::Off);
    }
    /** 'off': true when automatic renewal is off, null when its saved data cannot be read. 'accountOff': the account's Renewals
     * switch is off. 'sync': StaffDomainSync::sync(). 'read': its ReadState. 'noAccount': no registrar account matches. 'status' and 'note': DomainDecisions::status() and note(). */
    private function row(Domain $record): array
    {
        $records = $this->getTableRecords();
        $this->rows ??= new \WeakMap();
        $cached = $this->rows[$records] ?? [];
        if (!array_key_exists($record->id, $cached)) {
            $page = collect(method_exists($records, 'items') ? $records->items() : $records->all())->filter(fn ($r) => $r instanceof Domain);
            if (!$page->contains('id', $record->id)) { $page = collect([$record]); }
            $accounts = Account::whereIn('server_id', $page->pluck('server_id')->unique()->values()->all())->get();
            $inputs = StaffDomainInputs::for($page, $this->orders());
            $accountOff = [];
            foreach ($page as $d) {
                $account = $accounts->first(fn (Account $a) => (int) $a->server_id === (int) $d->server_id && $a->registrar_key === $d->registrar_key
                    && $a->account_fingerprint === $d->account_fingerprint);
                // One switch read per account on the page, by the domain page's rule.
                $byServer = $accounts->first(fn (Account $a) => (int) $a->server_id === (int) $d->server_id && $a->registrar_key === $d->registrar_key);
                $off = $d->billing_managed && $byServer ? ($accountOff[$byServer->id] ??= DomainDecisions::accountRenewalsOff($d, $byServer)) : false;
                $read = $inputs[$d->id]['reads']->of($d);
                $sync = StaffDomainSync::sync($d, $account, $read->stopped, accountLoaded: true);
                $status = DomainDecisions::status($d, $inputs[$d->id]);
                // The short Note shows one clause. A general reason like “Order cancelled” would hide the open review.
                $noted = in_array($status['alert'] ?? null, ['departure_review', 'acquisition_late_money'], true)
                    ? [...$status, 'reason' => null] : $status;
                $cached[$d->id] = ['off' => $inputs[$d->id]['off'], 'accountOff' => $off, 'sync' => $sync, 'read' => $read, 'noAccount' => $account === null, 'status' => $status,
                    'note' => DomainDecisions::note($noted, $sync, $account === null, $d, $read)];
            }
            $this->rows[$records] = $cached;
        }
        return $cached[$record->id];
    }
}
