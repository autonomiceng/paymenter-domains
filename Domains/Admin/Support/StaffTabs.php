<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Navigation\NavigationItem;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{DomainSettings,RegistrarSetup,WhatYouSell};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource,OperationResource,RoutingProfileResource,TldResource};
/** The tabs under each of the three menu items, as label => [allowed, address, count]. Explicit, because generateNavigationItems() skips pages left out of the menu. */
final class StaffTabs
{
    /** The title over every Settings tab. */
    public const SETTINGS='Domain settings';
    /** @return list<NavigationItem> */
    public static function domains(string $active): array
    {
        return self::items($active,['All domains'=>[DomainResource::canViewAny(),fn()=>DomainResource::getUrl('index')],
            'Registrar requests'=>[OperationResource::canViewAny(),fn()=>OperationResource::getUrl('index'),OperationResource::getNavigationBadge(...)]]);
    }
    /** The rules every account shares open first. @return list<NavigationItem> */
    public static function settings(string $active): array
    {
        return self::items($active,['Shared rules'=>[DomainSettings::canAccess(),fn()=>DomainSettings::getUrl()],'Registrars'=>[RegistrarSetup::canAccess(),fn()=>RegistrarSetup::getUrl()],
            'Nameserver templates'=>[RoutingProfileResource::canViewAny(),fn()=>RoutingProfileResource::getUrl('index')]]);
    }
    /** @return list<NavigationItem> */
    public static function tlds(string $active): array
    { return self::items($active,['All TLDs'=>[TldResource::canViewAny(),fn()=>TldResource::getUrl('index')],'For sale'=>[WhatYouSell::canAccess(),fn()=>WhatYouSell::salesUrl()]]); }
    /** @return list<NavigationItem> */
    public static function tldCatalogue(string $active,array $scope): array
    {
        $allowed=TldResource::canViewAny();
        return self::items($active,[
            'All TLDs'=>[$allowed,fn()=>TldResource::getUrl('index',$scope)],
            'For sale'=>[$allowed,fn()=>TldResource::getUrl('index',[...$scope,'filters'=>[...($scope['filters']??[]),'for_sale'=>['isActive'=>1]]])],
        ]);
    }
    /** One tab left is no choice, so it draws no row. A page the panel never registered drops out. */
    private static function items(string $active, array $tabs): array
    {
        $items=[];
        foreach ($tabs as $label=>$tab) {
            if (!$tab[0]) { continue; }
            try { $item=NavigationItem::make($label)->url($tab[1]())->isActiveWhen(fn()=>$label===$active)->badge($tab[2]??null,'warning'); } catch (\Throwable) { continue; }
            $items[]=$item;
        }
        return count($items)>1 && count(array_filter($items, static fn (NavigationItem $item): bool => $item->isActive())) === 1 ? $items : [];
    }
}
