<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages;
use Filament\Actions\Action;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Trace;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\DnsTemplateActions;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Row,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{RecordDetailPage,Section};
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Plain,Reader,State};
use Paymenter\Extensions\Servers\Domains\Services\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites;
/** A DNS template: its nameservers and availability for new registrations. Edit and Delete are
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
        $r=$this->getRecord();
        return Head::make((string)$r->name,Reader::Staff)->note($r->enabled?'This template is on.':'This template is off.');
    }
    public function getBreadcrumbs(): array{return [RoutingProfileResource::getUrl()=>'DNS templates',$this->getTitle()];}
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
        $refusal = SiteDnsDefault::usesRefusal($r->id);
        $reason = $r->enabled ? $refusal : null;
        $enabled = Row::make('Enabled', Value::plain($r->enabled ? Plain::On : Plain::Off, $reason))
            ->actions($this->enableAction(), $this->disableAction());
        $controls = [$enabled];
        if ($refusal && Staff::can(DnsTemplateWrites::MANAGE)) {
            $controls[] = Row::make('Can delete', Value::plain(Plain::No, $refusal));
        }
        return [Section::make('Records', $records), Section::make('Template', $controls)];
    }
    protected function rail(): array
    {
        $r = $this->getRecord();
        $default = SiteDnsDefault::profile();
        $isDefault = $default?->id === $r->id;
        $new = Row::make('New domains', Value::plain($isDefault ? Plain::Yes : Plain::No,
            $isDefault ? 'Transfers keep their own nameservers.' : null));
        if ($default && !$isDefault) {
            $new->actions(Sheet::link('default_template', $default->name.' is used', RoutingProfileResource::getUrl('view', ['record' => $default])));
        }
        $trace = Trace::make(Reader::Staff);
        $events = Audit::rows('dns_profile',(int)$r->id,null,Sheet::RAIL_STEPS);
        foreach ($events as $event) {
            $trace->step($event->kind === 'deployment_dns_default' ? 'Deployment template added' : 'Template saved', null, \Carbon\CarbonImmutable::parse($event->occurred_at,'UTC'));
        }
        return [Section::make('Used by', [$new]),
            Section::make('History', $events->isEmpty() ? [] : [$trace], $events->isEmpty() ? 'No history yet.' : null)];
    }
}
