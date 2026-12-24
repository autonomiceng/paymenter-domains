<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages;
use App\Models\{Server, Service, User};
use Filament\Actions\Action;
use Filament\Forms\Components\{Checkbox, Select, TextInput, Toggle};
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\Page;
use Filament\Schemas\{Schema, Components\Section, Components\Actions};
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row, Value};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Data\Adoption\{RefusalCode, Review, StaffContext, Target};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Reader, StaffTime, State};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\{AdoptionCommit, AdoptionReader, AdoptionRefused, AdoptionRenewalEligibility};
/** Native staff wizard. Private review facts stay in an encrypted ticket. */
class AdoptDomain extends Page
{
    protected static string $resource = DomainResource::class;
    protected \Filament\Support\Enums\Width|string|null $maxContentWidth = Sheet::WIDTH;
    #[\Livewire\Attributes\Locked] public array $target = [];
    #[\Livewire\Attributes\Locked] public array $review = [];
    #[\Livewire\Attributes\Locked] public string $reason = '';
    #[\Livewire\Attributes\Locked] public ?string $ticket = null;
    #[\Livewire\Attributes\Locked] public ?int $adoptedId = null;
    #[\Livewire\Attributes\Locked] public ?string $refusal = null;
    public function mount(): void { self::permission(); }
    private static function permission(): void { abort_unless(Staff::can(Staff::ADOPT_PREVIEW), 403); }
    // One name from the Domains list button to the crumb and the title.
    public function getTitle(): string { return 'Import domain'; }
    public function getBreadcrumb(): string { return $this->getTitle(); }
    protected function getHeaderActions(): array { return []; }
    public function chooseAction(): Action
    {
        return Action::make('choose')->label($this->target ? 'Change selection' : 'Choose customer and service')
            ->modalHeading('1. Choose the domain service')->modalSubmitActionLabel('Use selection')->schema([
                Select::make('customer')->label('Customer')->required()->searchable()->live()
                    ->getSearchResultsUsing(fn (string $search) => self::customerOptions($search))
                    ->getOptionLabelUsing(fn ($value) => self::customerOptions((string) $value)[$value] ?? null),
                Select::make('service')->label('Domain service')->required()->searchable()
                    ->rule(fn ($get) => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                        $s = Service::whereKey($value)->where('user_id', $get('customer'))->first(); $a = Account::where('server_id', $get('account'))->first();
                        if ($s && $a && is_string($why = self::targetFor($s, $a))) { $fail($why); }
                    })
                    ->options(fn ($get) => Service::where('user_id', $get('customer'))->whereHas('product.server', fn ($q) => $q->where('extension', 'Domains'))
                        ->orderBy('id')->limit(100)->get()->mapWithKeys(fn ($s) => [$s->id => 'Service #'.$s->id.' ('.($s->properties()->where('key', 'domain')->value('value') ?? 'No domain field').')'])->all()),
                Select::make('account')->label('Registrar account')->required()->options(fn () => self::accountOptions()),
            ])->action(function (array $data): void {
                self::permission(); $this->review = []; $this->ticket = null; $this->reason = ''; $this->adoptedId = null; $this->refusal = null;
                $s = Service::whereKey($data['service'])->where('user_id', $data['customer'])->firstOrFail();
                $a = Account::where('server_id', $data['account'])->firstOrFail();
                $target = self::targetFor($s, $a); abort_unless(is_array($target), 422); // The form rule explains this first.
                $this->target = $target;
                unset($this->cachedSchemas['content']);
            });
    }
    /** Customers for the search box: an id always; name or email only for roles that may read user details. */
    public static function customerOptions(string $search): array
    {
        $search = trim($search); $details = Staff::can('admin.users.view'); $id = ctype_digit($search) ? (int) $search : null;
        if ($id === null && !$details) { return []; }
        $like = '%'.addcslashes($search, '%_\\').'%';
        return User::where(fn ($q) => $id !== null ? $q->whereKey($id) : $q->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('email', 'like', $like))
            ->orderBy('id')->limit(25)->get()->mapWithKeys(fn ($u) => [$u->id => $details ? $u->name.', '.$u->email : 'Customer #'.$u->id])->all();
    }
    /** Accounts whose registrar can read a domain for import, by name, with their mode. */
    public static function accountOptions(): array
    {
        $bindings = app(AccountBindings::class);
        $accounts = Account::orderBy('server_id')->get()->filter(function (Account $a) use ($bindings): bool {
            try { $bindings->requireAdoptionSource($a->registrar_key); return true; } catch (\Exception) { return false; }
        }); $names = Server::whereIn('id', $accounts->pluck('server_id'))->pluck('name', 'id');
        return $accounts->mapWithKeys(fn ($a) => [$a->server_id => ($names[$a->server_id] ?? 'Account #'.$a->server_id).', '.($a->environment === 'test' ? 'Test' : 'Live')])->all();
    }
    /** The import target for this service and account, or the sentence that says why it can't be one. */
    private static function targetFor(Service $s, Account $a): array|string
    {
        if ((int) $s->product?->server_id !== (int) $a->server_id) { return 'This service is on another registrar account. Pick that account.'; }
        $names = $s->properties()->where('key', 'domain')->pluck('value');
        try { if ($names->count() !== 1) { throw new \DomainException; } $name = CanonicalName::normalize($names->sole()); }
        catch (\Throwable) { return 'This service has no domain field. Pick another service.'; }
        return ['name' => $name, 'customer' => (int) $s->user_id, 'service' => (int) $s->id, 'account' => (int) $a->server_id, 'environment' => $a->environment];
    }
    public function readbackAction(): Action
    {
        return Action::make('readback')->label('Check domain')->visible(fn () => $this->target !== [] && $this->adoptedId === null)
            ->modalHeading('2. Check the domain at the registrar')->modalSubmitActionLabel('Check domain')
            ->schema([TextInput::make('reason')->label('Reason')->required()->maxLength(500)->rules(['regex:'.StaffReason::SINGLE_LINE])
                ->helperText('Say how you confirmed this customer and service. Leave out contacts and credentials.'),
                Toggle::make('do_not_renew')->label('Do not renew')->helperText('The domain ends at its expiry date. No renewal invoice, reminder or request goes out.')])
            ->action(function (array $data): void {
                self::permission(); $this->review = []; $this->ticket = null; $this->refusal = null;
                try {
                    $t = $this->target; $context = new StaffContext((int) Auth::id(), trim($data['reason']), (bool) ($data['do_not_renew'] ?? false));
                    $this->reason = $context->reason;
                    $result = app(AdoptionReader::class)->preview(new Target($t['name'], $t['service'], $t['customer'], $t['account'], Environment::from($t['environment'])), $context);
                    $this->review = $result->jsonSerialize(); $this->ticket = $result->ticket();
                } catch (\Throwable $e) { $this->diagnostic($e, 'preview'); $this->review = (new Review('preview_failed'))->jsonSerialize(); }
                unset($this->cachedSchemas['content']);
            });
    }
    private function admission(): ?RefusalCode
    { return AdoptionCommit::admission(User::find(Auth::id()), $this->review['code'] ?? null, $this->review['details']['environment'] ?? null,
        $this->review['observed_at'] ?? null, app(Clock::class)->now()->getTimestamp()); }
    private function confirmable(): bool { return $this->ticket !== null && $this->adoptedId === null && $this->admission() === null; }
    public function confirmAction(): Action
    {
        return Action::make('confirm')->label('Confirm import')->visible(fn () => $this->ticket !== null && $this->adoptedId === null)
            ->disabled(fn () => !$this->confirmable())->modalHeading(fn () => 'Import '.($this->target['name'] ?? 'domain').' for '.$this->customerLabel())->modalSubmitActionLabel('Confirm import')
            ->modalDescription(function (): string {
                $facts = $this->review['details'] ?? [];
                return 'Service #'.$this->target['service'].', Account #'.$this->target['account']
                    .'. Expiry: '.self::when($facts['expiry'] ?? null, text: true).'. Annual charge: '.(($charge = Fact::money($facts['annual_charge'] ?? null)?->text) === null ? 'Unconfirmed' : $charge.' including tax').'. '
                    .Review::renewalNotice($facts).' '
                    .'Nothing is charged now. Reason: '.$this->reason;
            })
            ->schema([Toggle::make('verified')->label('I checked the details above.')->required()->accepted(),
                Checkbox::make('standard_price')->label(fn () => AdoptionRenewalEligibility::priceLabel($this->target['name']))
                    ->visible(fn () => Review::renewalCase($this->review['details'] ?? []) === 'unproven')])
            ->action(function (array $data): void {
                self::permission(); abort_unless($this->confirmable(), 403);
                try {
                    $d = app(AdoptionCommit::class)->confirm($this->ticket, Auth::user(), $data['standard_price'] ?? false);
                    $this->adoptedId = (int) $d->id; $this->refusal = null;
                } catch (\Throwable $e) { $this->diagnostic($e, 'confirmation'); $this->refusal = self::refused($e); $this->ticket = null; $this->review = []; }
                unset($this->cachedSchemas['content']);
            });
    }
    private function diagnostic(\Throwable $error, string $phase): void
    {
        if ($error instanceof AdoptionRefused) { return; }
        try { \Illuminate\Support\Facades\Log::warning('Domains adoption action failed.', [
            'phase' => $phase, 'exception_class' => $error::class, 'actor_id' => (int) Auth::id(),
            'service_id' => $this->target['service'] ?? null, 'server_id' => $this->target['account'] ?? null]); }
        catch (\Throwable) { /* Diagnostics must preserve fixed browser text. */ }
    }
    /** One plain sentence for a disabled confirm action, in the order staff can act on it. */
    private function unavailable(): ?string
    {
        if ($this->ticket === null || $this->confirmable()) { return null; }
        if ($this->admission() === RefusalCode::Disabled) { return "You can't confirm: import is off on this site. You can check domains, but nothing is imported."; }
        if (($this->review['code'] ?? null) !== 'ready') { return "You can't confirm: this check found a problem. Fix the issue in Result, then check again."; }
        if (($this->review['details']['environment'] ?? null) !== 'live') { return "You can't confirm: this is a test account. Pick a live account and check again."; }
        if ($this->admission() === RefusalCode::VerificationChanged) { return RefusalCode::VerificationChanged->message(); }
        return "You can't confirm: your role can check domains but not import them. Ask the site administrator.";
    }
    /** Fixed refusal sentences; exception text never reaches the browser. Mapped refusals are thrown before the attempt commits; anything else may follow a commit, so its outcome is reported as uncertain. */
    private static function refused(\Throwable $e): string
    {
        return match ($e instanceof AdoptionRefused ? $e->reason : null) {
            RefusalCode::VerificationChanged, RefusalCode::RequestChanged => 'Not imported: the check expired or a detail changed. Nothing was changed or charged. Check the domain again.',
            RefusalCode::Permission => 'Not imported: your role is missing a permission. Nothing was changed or charged. Ask the site administrator to check your role.',
            RefusalCode::ResultReview, RefusalCode::IdentityReview, RefusalCode::HoldingReview => 'Not imported: saved records for this name do not match this check. Nothing was changed or charged. Check the domain before you try again.',
            RefusalCode::Disabled => 'Not imported: import is off on this site. Nothing was changed or charged. Ask the site administrator.',
            default => "We can't tell if the import finished. See if this name now shows as imported before you check it again.",
        };
    }
    /** Registrar expiry and calendar dates for staff: date-only stays a date. An instant shows on the page in the viewer's
     * zone, or with $text in the site's staff zone, named. */
    public static function when(?string $value, bool $text = false): string|HtmlString
    {
        if ($value === null || $value === '') { return 'Unconfirmed'; }
        try {
            if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)) {
                return StaffTime::day(StaffTime::calendarDay($value, new \DateTimeZone('UTC'))) ?? 'Unconfirmed';
            }
            $at = (new \DateTimeImmutable($value))->getTimestamp();
            return $text ? StaffTime::at($at) : Sheet::moment($at);
        } catch (\Throwable) { return 'Unconfirmed'; }
    }
    private function customerLabel(): string
    { $id = $this->target['customer'] ?? null; return (Staff::can('admin.users.view') ? User::find($id)?->email : null) ?? 'Customer #'.($id ?? ''); }
    public function content(Schema $schema): Schema
    {
        self::permission(); $sections = []; $enabled = config('domains.adoption.enabled', false) === true;
        if ($enabled) {
            $sections[] = Section::make('Before you import')->description('Import charges nothing and does not renew the domain.')->schema([]);
        }
        $sections[] = Section::make('1. Customer, service and account')->schema([
            ...(!$enabled ? [Row::notice('import-off', Value::state(State::Paused, Reader::Staff, 'Importing is off. Your server administrator can turn it on.'), Sheet::link('import_docs', 'How to turn it on', 'https://github.com/autonomiceng/paymenter-domains/blob/main/docs/adoption.md#turn-on-imports', true))] : []),
            Row::make('Selected domain', Value::fact(Fact::entered($this->target ? $this->target['name'].', '.$this->customerLabel().', Service #'.$this->target['service'] : 'Choose a domain service.'))),
            Row::make('Registrar account', Value::fact(Fact::entered($this->target ? (Server::find($this->target['account'])?->name ?? 'Account #'.$this->target['account']).', '.($this->target['environment'] === 'test' ? 'Test account. It cannot confirm a live domain.' : 'Live') : 'Not selected'))),
            Actions::make([$this->chooseAction()])->columnSpanFull()]);
        if ($this->target && $this->adoptedId === null) { $sections[] = Section::make('2. Check at the registrar')->description('The result lasts 2 minutes.')->schema([Actions::make([$this->readbackAction()])]); }
        if ($this->refusal) { $sections[] = Section::make('Import not finished')->description($this->refusal)->schema([]); }
        if ($this->review && $this->adoptedId === null) {
            $details = $this->review['details'] ?? [];
            $facts = ['Result' => ($this->review['code'] ?? '') === 'ready' ? (($details['test_only'] ?? false) ? 'Test only. No real domain is imported.' : 'Checks passed') : $this->review['message'],
                'Expiry' => self::when($details['expiry'] ?? null), 'Renewal due' => ($details['do_not_renew'] ?? false) ? 'No renewal' : self::when($details['renewal_due'] ?? null),
                'Annual charge' => ($charge = Fact::money($details['annual_charge'] ?? null)?->text) === null ? 'Unconfirmed' : $charge.' (including tax)',
                'Price review' => Review::priceNotice($details['price_notice'] ?? null),
                'Past invoices' => array_map(fn ($i) => 'Invoice #'.$i['invoice_id'].' ('.ucfirst($i['status']).')', $details['history'] ?? []) ?: ['No verified past invoices.'],
                'Renewal' => Review::renewalNotice($details),
                'Reason' => $this->reason, 'Valid until' => isset($this->review['observed_at']) ? Sheet::moment($this->review['observed_at'] + 120) : 'Expired. Check again.'];
            $entries = []; foreach ($facts as $label => $value) { $entries[] = TextEntry::make('review_'.count($entries))->label($label)->state($value)->listWithLineBreaks(); }
            if ($why = $this->unavailable()) { $entries[] = TextEntry::make('unavailable')->label("Why you can't confirm")->hiddenLabel()->state($why)->columnSpanFull(); }
            $sections[] = Section::make('3. Review the details')->columns(2)->schema([...$entries, Actions::make([$this->confirmAction()])->columnSpanFull()]);
        }
        if ($this->adoptedId !== null) {
            $d = Domain::findOrFail($this->adoptedId);
            $sections[] = Section::make('Imported')->description(\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop::adopted(['domain' => $d]) ? 'Renewal off. No renewal invoices or reminders are scheduled.' : (AdoptionRenewalEligibility::unproven($d) ? AdoptionRenewalEligibility::STAFF : 'Domain imported. Renewals follow the normal rules.'))
                ->schema([TextEntry::make('adopted')->label('Domain')->state($d->domain.', Service #'.$d->service_id.', Expires '.StaffTime::day($d->provider_expires_at)),
                    Actions::make([Action::make('holding')->label('View imported domain')->url(DomainResource::getUrl('view', ['record' => $d->id]))])]);
        }
        return $schema->components($sections);
    }
}
