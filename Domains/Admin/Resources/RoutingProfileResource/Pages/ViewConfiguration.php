<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages;
use Filament\Actions\Action;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Trace;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DnsTemplateActions;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Row,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{RecordDetailPage,Section};
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Plain,Reader,State};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsTemplateWrites, SiteDnsDefault};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
/** A nameserver template: its nameservers and availability for new registrations. Edit and Delete are
 * the page's native header actions. */
class ViewConfiguration extends RecordDetailPage
{
    protected const PAGE_CLASSES = [...parent::PAGE_CLASSES, 'domains-template-detail'];
    protected static string $resource=RoutingProfileResource::class;
    /** The revision this page shows; writes from a stale page are refused. */
    #[Locked] public int $revision=0;
    public function mount(int|string $record): void{parent::mount($record);$this->revision=(int)$this->getRecord()->revision;}
    protected function head(): Head
    {
        return Head::make((string)$this->getRecord()->name,Reader::Staff);
    }
    public function getBreadcrumbs(): array{return [RoutingProfileResource::getUrl()=>'Nameserver templates',$this->getTitle()];}
    protected function actions(): array
    {
        $profile = $this->getRecord();
        return [Action::make('save')->label('Edit')->color('gray')->visible(fn () => DnsTemplateActions::canEditTemplate($profile))
            ->disabled(!$profile->readProfile())->tooltip(!$profile->readProfile() ? DnsTemplateWrites::UNREADABLE : null)
            ->url(RoutingProfileResource::getUrl('edit', ['record' => $profile])), $this->deleteAction()];
    }
    public function deleteAction(): Action { return DnsTemplateActions::deleteTemplate($this->getRecord(),$this->revision); }
    public function refreshTemplate(): void
    {
        $this->record=$this->getRecord()->fresh();$this->revision=(int)$this->record->revision;
        unset($this->cachedSchemas['infolist'],$this->cachedSchemas['content']);$this->cachedActions=[];$this->cachedHeaderActions=[];$this->cacheInteractsWithHeaderActions();
    }
    public function enableAction(): Action{return DnsTemplateActions::enable($this->getRecord(),$this->revision);}
    public function disableAction(): Action{return DnsTemplateActions::disable($this->getRecord(),$this->revision);}
    private static function list(array $items): Value{return ($fact=Fact::lines($items))===null?Value::plain(Plain::None):Value::fact($fact);}
    protected function sections(): array
    {
        $r=$this->getRecord();$profile=$r->readProfile();$staff=Reader::Staff;
        $unreadable=Value::state(State::CouldntRead,$staff);
        $records=$profile===null?[Row::notice('template',Value::state(State::CouldntRead,$staff,DnsTemplateWrites::UNREADABLE)),
                Row::make('Nameservers',$unreadable)] : [Row::make('Nameservers',self::list($profile->nameservers))];
        // A blocked switch or Delete gives its reason at the attempt.
        $enabled = Row::make('Enabled', Value::plain($r->enabled ? Plain::On : Plain::Off))->actions($this->enableAction(), $this->disableAction());
        return [Section::make('Template', [...$records, $enabled])];
    }
    protected function rail(): array
    {
        $r = $this->getRecord();
        $default = SiteDnsDefault::profile();
        $isDefault = $default?->id === $r->id;
        // A saved choice that can't be used is still the choice, so it never reads No.
        $saved = SiteDnsDefault::usesRefusal($r->id);
        $new = Row::make('Default nameservers', Value::plain($saved !== null ? Plain::Yes : Plain::No, $isDefault ? null : $saved));
        $new->actions($default && !$isDefault ? Sheet::link('default_template', $default->name.' is used', RoutingProfileResource::getUrl('view', ['record' => $default]))
            // Change leads to the row's editor, so only staff who get that editor see it.
            : Sheet::link('default_setting', 'Change', Staff::canEditDefaultDns() ? DomainSettings::at(DomainSettings::NAMESERVERS) : null));
        $trace = Trace::make(Reader::Staff);
        $events = Audit::rows('dns_profile',(int)$r->id,null,Sheet::RAIL_STEPS);
        foreach ($events as $event) {
            $trace->step($event->kind === 'deployment_dns_default' ? 'Template added' : 'Template saved', null, \Carbon\CarbonImmutable::parse($event->occurred_at,'UTC'));
        }
        return [Section::make('Used by', [$new]),
            Section::make('History', $events->isEmpty() ? [] : [$trace], $events->isEmpty() ? 'No history yet.' : null)];
    }
}
