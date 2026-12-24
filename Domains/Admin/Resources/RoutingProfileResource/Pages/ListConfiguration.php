<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{DefaultNameservers, StaffTabs};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DnsTemplateActions;
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{Column,RecordListPage};
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact,Plain,Reader,State};
/** Settings > Nameserver templates, a List page. Shared rules chooses the one new domains use. */
class ListConfiguration extends RecordListPage
{
    protected const PAGE_CLASSES = [...parent::PAGE_CLASSES, 'domains-template-list'];
    protected static string $resource=RoutingProfileResource::class;
    #[Locked] public int $createRevision = -1;
    public function getSubNavigation(): array{return StaffTabs::settings('Nameserver templates');}
    public function getBreadcrumbs(): array{return [];}
    protected function head(): Head{return Head::make(StaffTabs::SETTINGS,Reader::Staff);}
    protected function actions(): array{return [DnsTemplateActions::addTemplate()];}
    protected function columns(): array
    {
        return [
            Column::value('name','Template',fn(DnsTemplate $p): Value=>Value::fact(Fact::names([$p->name]))),
            // A retained template the editor would refuse reads Couldn't read, the same check as its detail page.
            Column::value('nameservers','Nameservers',fn(DnsTemplate $p): Value=>($r=$p->readProfile())?Value::fact(Fact::names([DefaultNameservers::summary($r->nameservers)])):Value::state(State::CouldntRead,Reader::Staff))->fill(),
            // A saved choice that can't be used is still the choice, as on its detail page.
            Column::value('default','Default',fn(DnsTemplate $p): Value=>match($saved=SiteDnsDefault::usesRefusal($p->id)){
                null=>Value::plain(Plain::No),SiteDnsDefault::RETAINED=>Value::plain(Plain::Yes,$saved),
                default=>Value::plain(Plain::Yes,SiteDnsDefault::refusal(Staff::canEditDefaultDns()))}),
            Column::value('enabled','Enabled',fn(DnsTemplate $p): Value=>Value::plain($p->enabled?Plain::On:Plain::Off)),
        ];
    }
    public function getTableRecords(): \Illuminate\Support\Collection|\Illuminate\Contracts\Pagination\Paginator|\Illuminate\Contracts\Pagination\CursorPaginator
    {
        $records = parent::getTableRecords();
        return $records instanceof \Illuminate\Pagination\LengthAwarePaginator && $records->onFirstPage() && !$records->hasMorePages()
            ? $records->getCollection() : $records;
    }
    protected function emptyLine(): array{return ['No nameserver templates','No nameserver templates match'];}
}
