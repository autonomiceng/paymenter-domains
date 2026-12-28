<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages;

use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\{Cancel, Halt};
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head, Partial};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{RecordDetailPage, Section};
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;

/** The long editors use the same staff actions, form state and submission checks as the domain sheet. */
class EditDomainSettings extends RecordDetailPage
{
    protected static string $resource = DomainResource::class;
    protected const PAGE_CLASSES = [...parent::PAGE_CLASSES, 'domains-setting-editor'];
    private const TITLES = ['contacts'=>'Edit contacts', 'dns'=>'DNS records', 'srv'=>'SRV records'];
    #[Locked] public string $kind;
    #[Locked] public bool $unreadable = false;
    public array $data = [];
    private ?array $edits = null;

    public function mount(int|string $record, string $kind = ''): void
    {
        abort_unless(isset(self::TITLES[$kind]), 404);
        $this->kind = $kind;
        parent::mount($record);
        try {
            $this->editor()->mount(['schema'=>$this->form, 'form'=>$this->form]);
            $this->unreadable = $this->editor()->getModalDescription() === OwnerRecords::HOSTS_UNREAD;
        } catch (Cancel|Halt) {
            $this->redirect($this->back());
        }
    }
    private function editors(): array
    {
        if ($this->edits !== null) { return $this->edits; }
        $domain=$this->getRecord();
        abort_if(DepartureChecks::suspected($domain), 403);
        $label=$this->kind==='contacts'?'Contacts':'DNS records';
        $actions=DomainEditActions::for($domain, editor:true)['rows'][$label]??[];
        $this->edits=[];
        foreach ($actions as $action) { $this->edits[$action->getName()]=$action->livewire($this); }
        return $this->edits;
    }
    private function editor(): Action
    {
        $action=$this->editors()['edit_'.$this->kind]??null;
        abort_unless($action && !$action->isDisabled(),403);
        return $action;
    }
    private function back(): string { return DomainResource::getUrl('view',['record'=>$this->getRecord()]); }
    protected function head(): Head { return Head::make(self::TITLES[$this->kind], Reader::Staff); }
    public function getBreadcrumbs(): array { return [$this->back()=>$this->getRecord()->domain, self::TITLES[$this->kind]]; }
    public function form(Schema $schema): Schema
    { return $this->editor()->getSchema($schema->statePath('data')); }
    protected function sections(): array
    {
        $action=$this->editor();
        $srv=$this->kind==='dns' && isset($this->editors()['edit_srv'])
            ? DomainResource::getUrl('settings',['record'=>$this->getRecord(),'kind'=>'srv']) : null;
        return [Section::body('domain-editor',[Partial::make('domains::admin.domain-editor',[
            'editor'=>$this,'back'=>$this->back(),'srv'=>$srv,'reason'=>$action->getModalDescription(),
        ])])];
    }
    public function save(): void
    {
        abort_if($this->unreadable,403);
        try { $this->editor()->data($this->form->getState())->call(); }
        catch (Halt|Cancel) { return; }
        $this->redirect($this->back());
    }
}
