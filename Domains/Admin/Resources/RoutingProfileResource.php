<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources;
use Paymenter\Extensions\Servers\Domains\Admin\Support\DomainReadResource;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites;
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\{EditConfiguration,ListConfiguration,ViewConfiguration};
class RoutingProfileResource extends DomainReadResource
{
    public static function canViewAny(): bool{return Staff::can(DnsTemplateWrites::VIEW);}
    protected static ?string $model=DnsTemplate::class;
    protected static ?string $navigationLabel='Nameserver templates';
    protected static string|\BackedEnum|null $navigationIcon='heroicon-o-document-duplicate';
    protected static bool $shouldRegisterNavigation=false;
    /** Resource pages take the tab position from here, not from a page property. Top, as on the plain pages of the area. */
    protected static ?\Filament\Pages\Enums\SubNavigationPosition $subNavigationPosition=\Filament\Pages\Enums\SubNavigationPosition::Top;
    protected static ?string $modelLabel='Nameserver template';
    protected static ?string $pluralModelLabel='Nameserver templates';
    protected static ?string $breadcrumb='Nameserver templates';
    protected static ?string $slug='nameserver-templates';
    public static function getPages(): array{return ['index'=>ListConfiguration::route('/'),'view'=>ViewConfiguration::route('/{record}'),'edit'=>EditConfiguration::route('/{record}/edit')];}
}
