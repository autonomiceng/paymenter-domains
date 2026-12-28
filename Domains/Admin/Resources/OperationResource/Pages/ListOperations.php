<?php
// Adapted from Enom 444f31c ListOperations; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{NavigationCount, StaffTabs};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, OperationQueries, PaidUncertainty, RequestFacts};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head, Row, SettingsRow, Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{Column, Filter, RecordListPage, Section};
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactStepRetries;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Reader, State};
/** Domains > Registrar requests, a List page: every request with its status, note and registrar account. */
class ListOperations extends RecordListPage
{
    protected const PAGE_CLASSES = [...parent::PAGE_CLASSES, 'domains-holdings-list'];
    protected static string $resource = OperationResource::class;
    /** Request-scoped reads of the Orders switches and this reader's grants, so the Status filter and every row's word agree. Protected, so never part of the Livewire snapshot. */
    protected ?array $read = null;
    protected ?\WeakMap $rowStatus = null;
    /** The tab's count and the list under it say one number. */
    public function mount(): void { parent::mount(); NavigationCount::forget('requests'); }
    public function getSubNavigation(): array { return StaffTabs::domains('Registrar requests'); }
    protected function head(): Head { Staff::requireView(); return Head::make('Domains', Reader::Staff); }
    public function getBreadcrumbs(): array { return []; }
    /** The store's Test mode for the rows' tags (DemoData::tag), read once and only when a test row shows. */
    private function store(Operation $o): bool|string
    {
        if (!$o->test_account) { return false; }
        if (! array_key_exists('store', $this->read ?? [])) { $this->read['store'] = app(Storefront::class)->testMode(); }
        return $this->read['store'];
    }
    private function grants(): \Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants { return $this->read['grants'] ??= Staff::requireView(); }
    private function off(): array { return $this->read['off'] ??= OperationQueries::ordersOffAccounts(); }
    private function status(Operation $o): array
    {
        $rows = $this->rowStatus ??= new \WeakMap();
        return $rows[$o] ??= RequestFacts::status($o, OperationQueries::ordersOff($o, $this->off()), grants: $this->grants(), accounts: $this->off());
    }
    protected function query(): Builder
    {
        $test=Account::select('id')->where('environment','test')->whereColumn('domains_accounts.server_id','domains_operations.server_id')
            ->whereColumn('domains_accounts.registrar_key','domains_operations.registrar_key')->whereColumn('domains_accounts.account_fingerprint','domains_operations.account_fingerprint');
        return OperationResource::getEloquentQuery()->addSelect(['test_account'=>$test])->afterQuery(static function ($rows): void {
            Operation::loadAcquisitionAttempts($rows, sends: true);
        });
    }
    protected function rowUrl(\Illuminate\Database\Eloquent\Model $record): ?string { return OperationResource::getUrl('view', ['record' => $record]); }
    private function heldPaid(Builder $query): Builder
    {
        return OperationQueries::status($query->where('funding_basis','paid_invoice'), ['on_hold'], $this->off());
    }
    protected function notices(): array
    {
        $count=$this->heldPaid(OperationResource::getEloquentQuery())->count();
        if (!$count) { return []; }
        $url=OperationResource::getUrl('index',['filters'=>['paid_hold'=>['isActive'=>true]]]);
        $label=$count===1?'1 paid order on hold':number_format($count).' paid orders on hold';
        return [Section::notice(Row::notice('paid-hold', Value::state(State::NeedsReview,Reader::Staff),
            \Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet::link('held_orders',$label,$url)))];
    }
    protected function columns(): array
    {
        $servers = \App\Models\Server::pluck('name', 'id')->all();
        return [
            Column::value('id', 'Request', fn (Operation $o): Value => Value::fact(Fact::names([Labels::action($o->action).' #'.$o->id]))
                ->tagged(DemoData::label(OperationResource::demo($o), (bool)$o->test_account, inline: true, store: $this->store($o))))->sortable(),
            Column::domain('domain.domain', 'Domain', false)->searchable(),
            Column::value('created_at', 'Created', fn (Operation $o): Value => Value::fact(Fact::date($o->created_at->getTimestamp(), Reader::Staff)))->sortable(),
            Column::value('state', 'Status', fn (Operation $o): Value => Value::state(RequestFacts::state($this->status($o)), Reader::Staff, null, 'request-'.$o->id)),
            Column::note('note', 'Note', fn (Operation $o): ?string => isset($this->rowStatus[$o]) ? $this->rowStatus[$o]['reason']
                : RequestFacts::reason($o, OperationQueries::ordersOff($o, $this->off()), $this->grants(), $this->off())),
            Column::value('server_id', 'Registrar account', static fn (Operation $o): Value => isset($servers[$o->server_id])
                ? Value::fact(Fact::names([$servers[$o->server_id]]))
                : Value::state(State::NotConnected, Reader::Staff, 'Registrar account not found. Check Registrars.'))->optional(),
        ];
    }
    protected function filters(): array
    {
        // A held request reads Under review, so one word picks both.
        $words = []; $holding = (int) ($this->tableFilters['domain']['value'] ?? 0);
        foreach (array_keys(RequestFacts::STATUSES) as $key) { if ($key !== 'on_hold') { $words[$key] = RequestFacts::state(['label' => RequestFacts::STATUSES[$key][0]])->label(); } }
        return [
            Filter::select('status', 'Status', $words)->multiple()->query(fn (Builder $q, array $data): Builder => OperationQueries::status($q,
                in_array('under_review', $data['values'] ?? [], true) ? [...$data['values'], 'on_hold'] : ($data['values'] ?? []), $this->off())),
            // One holding, opened from its domain page. The search finds a name.
            ...($holding === 0 ? [] : [Filter::select('domain', 'Domain', Domain::whereKey($holding)->pluck('domain', 'id')->all())
                ->query(fn (Builder $q, array $data): Builder => filled($data['value'] ?? null) ? $q->where('domain_id', (int) $data['value']) : $q)]),
            // Every request the customer is billed for, paid or not. Complimentary requests carry a $0 receipt; DNS or nameserver changes carry none.
            Filter::toggle('paid_hold', 'Paid orders on hold', fn (Builder $query): Builder => $this->heldPaid($query)),
            Filter::toggle('paid', 'Billed to customer', fn (Builder $q): Builder => $q->where('funding_basis','paid_invoice')),
            Filter::toggle('paid_uncertainty', 'No registrar result yet', fn (Builder $q): Builder => OperationQueries::status(OperationQueries::paidUncertainty($q), PaidUncertainty::REQUEST_STATUSES, $this->off())),
            Filter::select('action', 'Type', collect(Operation::query()->distinct()->pluck('action'))->mapWithKeys(fn ($a) => [$a => Labels::action($a)])->sort()->all())->multiple()
                ->query(fn (Builder $q, array $data): Builder => filled($data['values'] ?? []) ? $q->whereIn('action', $data['values']) : $q),
            Filter::select('server_id', 'Registrar account', \App\Models\Server::whereIn('id', Operation::query()->distinct()->pluck('server_id'))->pluck('name', 'id')->all())->multiple()
                ->query(fn (Builder $q, array $data): Builder => filled($data['values'] ?? []) ? $q->whereIn('server_id', $data['values']) : $q),
        ];
    }
    protected function defaultSort(): ?array { return ['id', 'desc']; }
    protected function searchLabel(): ?string { return 'Search domain'; }
    protected function emptyLine(): array { return ['No registrar requests', 'No requests match']; }
    /** What happens by itself to a paid order before the registrar has it. Each timing is the constant the scheduler
     * uses, so the page can't drift from the code. Only a registrar that saves a contact profile before a purchase has the contact step. */
    protected function help(): array
    {
        $waits=array_map(static fn(int $wait): string=>Fact::waits([$wait])->text,ContactStepRetries::WAITS);$contacts=collect(RegistrarRegistry::connected())->first(static fn($profile): bool=>$profile->profileFirst);
        return [Section::make('Paid orders on hold',[
            SettingsRow::make('Name taken',Value::fact(Fact::words('Refund starts automatically at the next order check'),'Staff review premium names and unsupported orders.')),
            SettingsRow::make('Insufficient registrar funds',Value::fact(Fact::words('Refund starts automatically if funds are still short after '.Fact::waits([FundsWaits::WAIT_DAYS*86400])->text)))
                ->help('The wait starts when we first confirm the shortfall.'),
            ...($contacts===null?[]:[SettingsRow::make($contacts->name.' contact setup failed',Value::fact(Fact::words('Retry after '.array_shift($waits).', then '.implode(' later, then ',$waits).' later'),
                'If '.$contacts->name.' didn’t reply, retry just once after '.intdiv(BalanceRetries::DAILY_WAIT,3600).' hours.'))->help('Staff review unresolved orders. Release the order if allowed, or cancel and refund it.')]),
        ],'AE Stripe refunds go back to the card. Other payments return as account credit.','paid-orders')];
    }
}
