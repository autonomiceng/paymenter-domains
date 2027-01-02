<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\{Checkbox, Select, TextInput};
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\Page;
use Filament\Schemas\{Schema, Components\Actions, Components\Group};
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row, Value};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\{RefusalCode, Review, StaffContext, Target};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Reader, StaffTime, State};
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\{AdoptionCommit, AdoptionDraft, AdoptionReader, AdoptionRefused, AdoptionRenewalEligibility, AdoptionSite, ImportInventory};

class AdoptDomain extends Page
{
    protected static string $resource = DomainResource::class;
    protected \Filament\Support\Enums\Width|string|null $maxContentWidth = Sheet::WIDTH;
    #[Locked] public ?int $account = null;
    #[Locked] public array $accounts = [];
    #[Locked] public array $rows = [];
    #[Locked] public array $target = [];
    #[Locked] public array $review = [];
    #[Locked] public ?string $ticket = null;
    #[Locked] public ?int $adoptedId = null;
    #[Locked] public ?string $refusal = null;
    public ?string $customer = null;
    public ?string $originalOrderDate = null;
    public string $reason = '';
    public bool $stop = false;
    public bool $standard = false;

    public function getTitle(): string
    { return $this->ticket ? 'Review import' : ($this->target ? 'Import domain' : 'Import domains'); }
    public function getBreadcrumb(): string { return 'Import domains'; }

    private function blocked(): ?string
    {
        $r = $this->review['details'];
        if ($r['test_only'] && (!($r['test_import_allowed'] ?? false) || !AdoptionSite::allows($r['environment']))) {
            return 'To import a test domain, use a shop with test payments and only test registrar accounts.';
        }
        if (config('domains.adoption.enabled', false) !== true) { return 'Imports are off. Ask the site administrator to turn them on.'; }
        if (!collect(AdoptionCommit::PERMISSIONS)->every(fn ($p) => Staff::can($p))
            || (!$this->target['service'] && !AdoptionDraft::allowed(Staff::viewer(Auth::user())))) {
            return 'Your role can only review this import. Ask the site administrator for permission to import.';
        }
        return null;
    }

    private function today(): string
    { return app(Clock::class)->now()->setTimezone(StaffTime::zone())->format('Y-m-d'); }

    public function mount(): void
    {
        if (request()->query->has('account')) {
            $id = filter_var(request()->query('account'), FILTER_VALIDATE_INT);
            abort_unless($id && $id > 0, 404);
            $this->account = $id;
        }
        $this->refreshList();
    }
    public function hydrate(): void { abort_unless(Staff::can(Staff::ADOPT_PREVIEW), 403); }

    protected function getHeaderActions(): array
    {
        return [Sheet::button(Action::make('refreshList')->label('Refresh')->visible(fn () => !$this->target)
            ->action(fn () => $this->refreshList()))];
    }

    private function refreshList(): void
    {
        abort_unless(Staff::can(Staff::ADOPT_PREVIEW) && !$this->target, 403);
        $this->reset('adoptedId', 'refusal', 'rows');
        $accounts = app(ImportInventory::class)->accounts();
        $this->accounts = $this->account === null ? $accounts : [$this->account => $accounts[$this->account] ?? abort(404)];
        if ($this->accounts) { $this->js('$wire.scan()'); }
        unset($this->cachedSchemas['content']);
    }

    private function pending(): array
    {
        return array_filter($this->accounts, fn ($group) => !isset($group['names']) && !isset($group['error']));
    }

    public function scan(?int $retry = null): void
    {
        abort_unless(Staff::can(Staff::ADOPT_PREVIEW) && !$this->target, 403);
        $id = $retry ?? array_key_first($this->pending());
        if ($id === null) { return; }
        $group = $this->accounts[$id] ?? abort(422);
        $this->reset('adoptedId', 'refusal');
        $inventory = app(ImportInventory::class);
        unset($group['names'], $group['error'], $group['unsupported']);
        try { $group['names'] = $inventory->scan($id); }
        catch (\BadMethodCallException) {
            $registrar = RegistrarFacts::account($id)?->registrar_key;
            $group['unsupported'] = true;
            $group['error'] = $registrar && !app(AccountBindings::class)->hasRegistrar($registrar)
                ? RegistrarFacts::off($registrar) : 'Not supported by this registrar.';
        }
        catch (\Throwable $e) { $this->diagnostic($e, 'inventory'); $group['error'] = "Couldn't get the full list."; }
        $group['checked'] = app(Clock::class)->now()->getTimestamp();
        $this->accounts[$id] = $group;
        $pending = $this->pending();
        $this->rows = $inventory->unmatched(array_diff_key($this->accounts, $pending));
        if ($pending && $retry === null) { $this->js('$wire.scan()'); }
        // Keep all claims until the last account has had a chance to report a duplicate.
        if (!$pending) {
            foreach ($this->accounts as $id => $group) {
                $inventory->remember($id, $group, $this->rows[$id] ?? []);
                $this->accounts[$id]['names'] = array_intersect_key($group['names'] ?? [], $this->rows[$id] ?? []);
            }
        }
        unset($this->cachedSchemas['content']);
    }

    public function choose(int $account, string $name): void
    {
        $row = $this->rows[$account][$name] ?? null;
        abort_unless($row && !$row['problem'] && !$this->target && !$this->pending(), 422);
        $this->reset('adoptedId', 'refusal', 'review');
        $this->target = compact('account', 'name') + $row;
        $this->js('window.scrollTo(0,0)');
        unset($this->cachedSchemas['content']);
    }

    public function cancel(): void
    {
        if (!$this->ticket) { $this->reset('target', 'reason', 'customer', 'originalOrderDate', 'stop'); }
        $this->reset('review', 'ticket', 'standard', 'refusal');
        $this->resetValidation();
        $this->js('window.scrollTo(0,0)');
        unset($this->cachedSchemas['content']);
    }

    public function check(): void
    {
        $t = $this->target;
        abort_unless($t && !$this->ticket, 422);
        $this->validate(['reason' => ['required', 'max:500', 'regex:'.StaffReason::SINGLE_LINE]]
            + ($t['service'] ? ['originalOrderDate' => 'prohibited'] : [
                'customer' => ['required', 'integer', 'min:1', 'exists:users,id'],
                'originalOrderDate' => ['nullable', 'date_format:Y-m-d', 'after:1970-01-01', 'before_or_equal:'.$this->today()],
            ]),
            ['reason.required' => 'Enter how you verified ownership.', 'customer.required' => 'Choose a customer.',
                'originalOrderDate.date_format' => 'Enter a valid order date.', 'originalOrderDate.before_or_equal' => 'Choose today or an earlier date.']);
        $this->reset('refusal', 'standard');
        try {
            $target = new Target($t['name'], $t['service'], $t['customer'] ?? (int) $this->customer, $t['account'],
                Environment::from($this->accounts[$t['account']]['environment']));
            $context = new StaffContext((int) Auth::id(), trim($this->reason), $this->stop, $this->originalOrderDate ?: null);
            $result = app(AdoptionReader::class)->preview($target, $context);
            if ($result->code === Review::READY) {
                $this->review = $result->jsonSerialize(); $this->ticket = $result->ticket();
                $this->js('window.scrollTo(0,0)');
            } else { $this->refusal = $result->jsonSerialize()['message']; }
        } catch (\Throwable $e) { $this->diagnostic($e, 'preview'); $this->refusal = Review::LABELS[Review::PREVIEW_FAILED]; }
        unset($this->cachedSchemas['content']);
    }

    public function confirm(): void
    {
        abort_unless($this->ticket && $this->blocked() === null, 403);
        try {
            $d = app(AdoptionCommit::class)->confirm($this->ticket, Auth::user(),
                $this->standard && Review::renewalCase($this->review['details']) === 'unproven');
        } catch (\Throwable $e) {
            $this->diagnostic($e, 'confirmation'); $this->cancel(); $this->refusal = self::refused($e); return;
        }
        $this->adoptedId = (int) $d->id;
        unset($this->accounts[$d->server_id]['names'][$d->domain], $this->rows[$d->server_id][$d->domain]);
        $this->reset('target', 'reason', 'customer', 'originalOrderDate', 'stop', 'standard', 'ticket');
        $this->js('window.scrollTo(0,0)');
        unset($this->cachedSchemas['content']);
    }
    /** Customers for the search box: an id always; name or email only for roles that may read user details. */
    public static function customerOptions(string $search): array
    {
        $search = trim($search); $details = Staff::can('admin.users.view'); $id = ctype_digit($search) ? (int) $search : null;
        if ($id === null && !$details) { return []; }
        $like = '%'.addcslashes($search, '%_\\').'%';
        $parts = explode(' ', $like, 2);
        return User::where(function ($q) use ($id, $like, $parts) {
            if ($id !== null) { return $q->whereKey($id); }
            $q->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('email', 'like', $like);
            if (isset($parts[1])) {
                $q->orWhere(fn ($q) => $q->where('first_name', 'like', $parts[0].'%')->where('last_name', 'like', '%'.trim($parts[1])));
            }
        })
            ->orderBy('id')->limit(25)->get()->mapWithKeys(fn ($u) => [$u->id => $details ? $u->name.', '.$u->email : 'Customer #'.$u->id])->all();
    }
    private function diagnostic(\Throwable $error, string $phase): void
    {
        if ($error instanceof AdoptionRefused) { return; }
        try { \Illuminate\Support\Facades\Log::warning('Domains adoption action failed.', [
            'phase' => $phase, 'exception_class' => $error::class, 'actor_id' => (int) Auth::id(),
            'service_id' => $this->target['service'] ?? null, 'server_id' => $this->target['account'] ?? null]); }
        catch (\Throwable) { /* Diagnostics must preserve fixed browser text. */ }
    }
    /** Fixed refusal sentences; exception text never reaches the browser. Mapped refusals are thrown before the attempt commits; anything else may follow a commit, so its outcome is reported as uncertain. */
    private static function refused(\Throwable $e): string
    {
        return match ($e instanceof AdoptionRefused ? $e->reason : null) {
            RefusalCode::VerificationChanged, RefusalCode::RequestChanged => 'Not imported: the check expired or a detail changed. Nothing was changed or charged. Review the import again.',
            RefusalCode::Permission => 'Not imported: your role is missing a permission. Nothing was changed or charged. Ask the site administrator to check your role.',
            RefusalCode::ResultReview, RefusalCode::IdentityReview, RefusalCode::HoldingReview => 'Not imported: saved records for this name do not match this check. Nothing was changed or charged. Check the domain before you try again.',
            RefusalCode::Disabled => 'Not imported: import is off on this site. Nothing was changed or charged. Ask the site administrator.',
            default => "We can't tell if the import finished. See if this name now shows as imported before you check it again.",
        };
    }

    private static function customerLabel(int $id): string
    { return self::customerOptions((string) $id)[$id] ?? 'Customer #'.$id; }

    private static function line(string $key, string $text, ?Action $action = null): Row
    { return Row::noticeText($key, Value::fact(Fact::words($text)), $action); }

    public string $domainSearch = '';

    public function content(Schema $schema): Schema
    {
        if ($this->ticket) { return $schema->components([Sheet::single($this->summary())]); }
        if ($this->target) {
            $id = $this->target['account'];
            return $schema->components([Sheet::single([Sheet::section($this->target['name'], $this->fields(),
                $this->accounts[$id]['label'], key: 'account'.$id)])]);
        }
        $sections = [];
        $pending = $this->pending();
        $owners = collect($this->rows)->flatMap(fn ($group) => array_column($group, 'customer'))->filter()->unique();
        $labels = Staff::can('admin.users.view') ? User::whereKey($owners->all())->get()->keyBy('id') : [];
        if ($this->adoptedId) { $sections[] = $this->completed(Domain::findOrFail($this->adoptedId)); }
        if (!$this->accounts) { $sections[] = self::line('accounts', 'Connect a registrar account under Registrars.'); }
        elseif (!$pending && !array_filter($this->rows) && !array_column($this->accounts, 'error')) {
            $sections[] = self::line('empty', 'No domains to import from '.collect($this->accounts)->pluck('label')->join(', ', ' or ').'.');
        } else {
            $query = strtolower(trim($this->domainSearch));
            $found = false;
            $sections[] = TextInput::make('domainSearch')->label('Search domains to import')->hiddenLabel()
                ->placeholder('Search domains to import')->prefixIcon('heroicon-m-magnifying-glass')
                ->live(debounce: 250)->extraFieldWrapperAttributes(['class'=>'domains-import-search']);
            foreach ($this->accounts as $id => $group) {
                $rows = [];
                if (isset($pending[$id])) { $rows[] = Row::notice('loading-'.$id, Value::state(State::Checking, Reader::Staff)); }
                if ($error = $group['error'] ?? null) {
                    $rows[] = !empty($group['unsupported']) ? self::line('failed-'.$id, $error)->named('import-warning')
                        : Row::notice('failed-'.$id, Value::warning($error), Sheet::button(Action::make('retry'.$id)->label('Try again')->action(fn () => $this->scan($id))))->named('inventory-retry');
                }
                $index = 0;
                foreach ($this->rows[$id] ?? [] as $name => $row) {
                    $key = 'choose'.$id.'_'.($index++);
                    if ($query !== '' && !str_contains(strtolower($name), $query)) { continue; }
                    $found = true;
                    $button = $pending || $row['problem'] ? null : Sheet::button(Action::make($key)->label('Import')
                        ->extraAttributes(['aria-label' => 'Import '.$name])->action(fn () => $this->choose($id, $name)));
                    $expiry = $row['day'] ? 'Expires '.Fact::day($row['day'])->text : null;
                    $note = $row['problem'];
                    if (!$note && $row['service']) {
                        $owner = $labels[$row['customer']] ?? null;
                        $label = $owner ? $owner->name.', '.$owner->email : 'Customer #'.$row['customer'];
                        $note = $label.' · Service #'.$row['service'];
                    }
                    $nameFact = $note ? Fact::lines([$name, $note]) : (Fact::host($name) ?? Fact::entered($name));
                    $rows[] = Row::noticeText($key, Value::fact($nameFact, $expiry), $button)->named('inventory');
                }
                if (!$rows && $query !== '') { continue; }
                $sections[] = Sheet::section($group['label'], $rows ?: [self::line('empty'.$id, 'No domains to import.')], key: 'account'.$id);
            }
            if (!$found && $query !== '' && !$pending) {
                $sections[] = self::line('no-matches', 'No domains match.');
            }
        }
        return $schema->components([Sheet::single($sections)]);
    }

    private function fields(): array
    {
        $fields = [];
        if ($this->target['service']) {
            $fields[] = TextEntry::make('owner')->label('Customer')
                ->state(self::customerLabel($this->target['customer']).' · Service #'.$this->target['service']);
        } else {
            $fields[] = match (true) {
                !Staff::can('admin.users.view') => TextInput::make('customer')->label('Customer ID')->required()->inputMode('numeric'),
                filled($this->customer) => TextEntry::make('owner')->label('Customer')->state(self::customerLabel((int) $this->customer))
                    ->afterContent(Action::make('changeCustomer')->label('Change')->link()->action(fn () => $this->clearCustomer())),
                default => Select::make('customer')->label('Customer')->searchable()->required()->live()->placeholder('Search by name or email')
                    ->getSearchResultsUsing(fn (string $search) => self::customerOptions($search))
                    ->getOptionLabelUsing(fn ($value) => self::customerLabel((int) $value)),
            };
        }
        $fields[] = TextInput::make('reason')->label('How did you verify ownership?')->required()->maxLength(500)
            ->helperText('Omit contact details and passwords.');
        if (!$this->target['service']) {
            $fields[] = TextInput::make('originalOrderDate')->type('date')->label('Original order date')
                ->extraInputAttributes(['min' => '1970-01-02', 'max' => $this->today()])->helperText('Leave blank to use today.')
                ->extraFieldWrapperAttributes(['class' => 'domains-import-date']);
        }
        $fields[] = Checkbox::make('stop')->extraInputAttributes(['checked' => $this->stop])->label('Do not renew')->helperText('No renewal invoice or request will go out. Required expiry notices still do.')->columnSpanFull();
        $rows = [Group::make($fields)->extraAttributes(['class' => 'domains-import-fields'])];
        $rows[] = $this->footer(Action::make('check')->label('Review import')->action(fn () => $this->check()), $this->refusal);
        return $rows;
    }

    private function footer(?Action $submit, ?string $message): Group
    {
        $cancel = Sheet::button(Action::make('cancel')->label($this->ticket ? 'Back' : 'Cancel')->action(fn () => $this->cancel()));
        $rows = [];
        if ($message) { $rows[] = self::line('consequence', $message)->named($this->refusal ? 'import-warning' : null); }
        $rows[] = Actions::make(array_filter([$submit, $cancel]))->key('importActions')->extraAttributes(['class' => 'domains-import-actions']);
        return Group::make($rows)->extraAttributes(['class' => 'domains-import-footer']);
    }

    public function clearCustomer(): void
    {
        $this->reset('customer');
        $this->updatedCustomer();
    }

    public function updatedDomainSearch(): void { unset($this->cachedSchemas['content']); }

    public function updatedCustomer(): void { unset($this->cachedSchemas['content']); }

    public function updatedStandard(): void { unset($this->cachedSchemas['content']); }

    private static function pair(Row $first, Row $second): Group
    { return Group::make([$first, $second])->extraAttributes(['class' => 'domains-import-pair']); }

    private function summary(): array
    {
        $r = $this->review['details']; $calendar = $r['calendar'];
        $identity = [
            Row::make('Registrar account', Value::fact(Fact::entered($this->accounts[$this->target['account']]['label']))),
            Row::make('Customer', Value::fact(Fact::entered(self::customerLabel($r['customer_id'])))),
            Row::make('Service', Value::fact(Fact::words($r['service_id'] ? '#'.$r['service_id'] : 'New annual domain service'))),
        ];
        if (!$r['service_id']) {
            $identity[] = Row::make('Order date', Value::fact(Fact::day($r['original_order_date'] ?? $this->today())));
        }
        if ($r['history']) { $identity[] = Row::make('Past invoices', Value::fact(Fact::lines(array_map(fn ($i) => 'Invoice #'.$i['invoice_id'].' ('.ucfirst($i['status']).')', $r['history'])))); }
        $expiry = strlen($r['expiry']) === 10 ? Fact::day($r['expiry']) : Fact::date(strtotime($r['expiry']), Reader::Staff);
        $terms = [Row::make('Expires', Value::fact($expiry))];
        $manual = Review::renewalCase($r) === 'unproven';
        if ($manual) {
            $terms[] = Group::make([Checkbox::make('standard')->live()->extraInputAttributes(['checked' => $this->standard])->label(AdoptionRenewalEligibility::priceLabel($r['name']))])
                ->extraAttributes(['class' => 'domains-import-fields']);
        }
        $warning = $r['price_notice'];
        $window = false;
        $near = !$r['do_not_renew'] && !$calendar;
        if ($r['do_not_renew']) {
            $terms[] = Row::make('Renewal', Value::fact(Fact::words('Do not renew'), 'No renewal invoice or request. Required expiry notices still go out.'));
        } elseif (!$r['renewal_eligibility']['eligible'] && !($manual && $this->standard)) {
            $terms[] = Row::make('Renewal price', Value::fact(Fact::words('Unconfirmed'),
                trim(AdoptionRenewalEligibility::STAFF.' '.Review::priceNotice($warning, false))))->named('import-info');
        } elseif ($r['complimentary']) {
            $terms[] = Row::make('Renewal price', Value::fact(Fact::words('Complimentary ($0.00)'), Review::priceNotice($warning, false)))->named('import-info');
        } else {
            $terms[] = Row::make('Renewal price', Value::fact(Fact::moneyText(Fact::money($r['gross'])->text.' including tax'),
                Review::priceNotice($warning)))->named('import-price');
            if ($calendar) {
                $window = BillingCalendar::reached($calendar['issue'], app(Clock::class)->now());
                $terms[] = self::pair(Row::make('Renewal invoice', Value::fact($window ? Fact::words('Today') : Fact::day($calendar['issue']))),
                    Row::make('Payment due', Value::fact(Fact::day($calendar['due']))));
            }
        }
        if ($near) { $terms[] = self::line('cutoff', DomainNotices::NEAR_DUE)->named('import-warning'); }
        $blocked = $this->blocked();
        $note = $window ? 'Import charges nothing. The renewal invoice may go out immediately.' : 'Nothing is charged now.';
        $terms[] = $this->footer($blocked ? null : Action::make('confirm')->label('Import domain')->action(fn () => $this->confirm()), $blocked ?? $note);
        return [Sheet::section($r['name'], $identity), Sheet::section('Renewal', $terms)];
    }

    private function completed(Domain $d): Row
    {
        $r = $this->review['details'];
        $flags = $d->observation['adoption_review'] ?? [];
        $outcome = match (true) {
            $r['do_not_renew'] => 'Renewal off.',
            $flags['near_due'] ?? false => DomainNotices::NEAR_DUE,
            AdoptionRenewalEligibility::unproven($d) => 'Confirm the price on the domain page to enable renewal.',
            $r['complimentary'] => 'Complimentary renewal.',
            $flags['inside_issue_window'] ?? false => 'The renewal invoice may go out immediately.',
            default => 'Next renewal invoice on '.Fact::day($r['calendar']['issue'])->text.'.',
        };
        return Row::notice('done', Value::state(State::Completed, Reader::Staff, $d->domain.' · '.self::customerLabel($d->user_id).' · Service #'.$d->service_id)->note($outcome),
            Sheet::go('holding', 'View domain', DomainResource::getUrl('view', ['record' => $d->id])))
            ->named($outcome === DomainNotices::NEAR_DUE ? 'import-warning' : null);
    }
}
