<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DnsTemplateActions;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Partial,Row,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{RecordDetailPage,Section};
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Reader,State};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsTemplateWrites as Writes, SiteDnsDefault};

class EditConfiguration extends RecordDetailPage
{
    public const REGISTRATION_DNS_CHANGED = 'New registrations with hosting use the edited nameservers.';
    public const REGISTRATION_DNS_UNCHANGED = 'Registration nameservers stay the same.';
    protected const PAGE_CLASSES = [...parent::PAGE_CLASSES, 'domains-template-detail'];
    protected static string $resource = RoutingProfileResource::class;
    public array $data = [];
    #[Locked] public int $revision;
    #[Locked] public int $defaultId;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $profile = $this->getRecord();
        $this->revision = $profile->revision;
        $this->defaultId = SiteDnsDefault::uses($profile->id) ? $profile->id : 0;
        $this->form->fill();
    }

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();
        abort_unless(DnsTemplateActions::canEditTemplate($this->getRecord()), 403);
        abort_unless($this->getRecord()->readProfile(), 409, Writes::UNREADABLE);
    }

    protected function head(): Head { return Head::make('Edit '.$this->getRecord()->name, Reader::Staff); }
    protected function browserTitle(): ?string { return $this->getRecord()->name.' - Edit'; }
    private function detailUrl(): string { return RoutingProfileResource::getUrl('view', ['record' => $this->getRecord()]); }
    public function getBreadcrumbs(): array
    {
        return [RoutingProfileResource::getUrl() => 'Nameserver templates', $this->detailUrl() => $this->getRecord()->name, 'Edit'];
    }
    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->live(debounce: 300)->components(DnsTemplateActions::templateFields($this->getRecord()));
    }
    protected function sections(): array
    {
        $profile = $this->getRecord();
        $rows = [Partial::make('domains::admin.template-editor', ['editor' => $this])];
        try {
            $draft = Writes::routingProfile($this->data);
            $saved = $profile->profile();
            $changes = [];
            $name = trim((string) ($this->data['name'] ?? ''));
            if ($name !== $profile->name) { $changes[] = 'Name changes to '.$name.'.'; }
            foreach (array_diff($saved->nameservers, $draft->nameservers) as $host) { $changes[] = 'Remove '.$host; }
            foreach (array_diff($draft->nameservers, $saved->nameservers) as $host) { $changes[] = 'Add '.$host; }
            $nsChanged = $saved->nameservers !== $draft->nameservers;
            if ($nsChanged && !$changes) { $changes[] = 'Nameserver order changes.'; }
            if ($changes) {
                $effect = $nsChanged && $this->defaultId
                    ? self::REGISTRATION_DNS_CHANGED : self::REGISTRATION_DNS_UNCHANGED;
                $rows[] = Row::make('What saving changes', Value::fact(Fact::lines($changes),
                    $effect.' Existing domains keep their live nameservers and records.'));
            }
        } catch (\InvalidArgumentException|\DomainException) {
            $rows[] = Row::make('What saving changes', Value::state(State::NeedsReview, Reader::Staff, 'Enter valid DNS targets to preview the changes.'));
        }
        $rows[] = Partial::make('domains::admin.template-editor-actions', ['cancelUrl'=>$this->detailUrl()]);
        return [Section::body('template', $rows)];
    }
    public function save(): void
    {
        $this->authorizeAccess();
        $data = $this->form->getState();
        $id = (int) $this->getRecord()->id;
        try {
            (new Writes())->run(Auth::user(), $id, 'save', $this->revision, 'Nameserver template saved', $data, $this->defaultId);
        } catch (\DomainException|\InvalidArgumentException|\Illuminate\Database\QueryException|\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DnsTemplateActions::failed($e, $id, 'save')->send();
            return;
        }
        Notification::make()->success()->title('Nameserver template saved')->send();
        $this->redirect($this->detailUrl());
    }
}
