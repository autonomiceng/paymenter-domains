<?php
// Adapted from Enom 444f31c OperationResource; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\{Builder,Model};
use Paymenter\Extensions\Servers\Domains\Admin\Support\NavigationCount;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\OperationQueries;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations,ViewOperation};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
class OperationResource extends Resource
{
    protected static ?string $model=Operation::class;
    protected static string|\BackedEnum|null $navigationIcon='heroicon-o-arrows-right-left';
    protected static string|\UnitEnum|null $navigationGroup='Domains';
    protected static ?string $navigationLabel='Registrar requests';
    protected static bool $shouldRegisterNavigation=false;
    /** Resource pages take the tab position from here, not from a page property. Top, as on the plain pages of the area. */
    protected static ?\Filament\Pages\Enums\SubNavigationPosition $subNavigationPosition=\Filament\Pages\Enums\SubNavigationPosition::Top;
    protected static ?string $modelLabel='registrar request';
    protected static ?string $pluralModelLabel='registrar requests';
    // Sentence case: Filament's default breadcrumb title-cases the plural label.
    protected static ?string $breadcrumb='Registrar requests';
    protected static ?string $slug='registrar-requests';
    public static function canViewAny(): bool { return Staff::can(); }
    public static function canView(Model $record): bool { return Staff::can(); }
    public static function canCreate(): bool { return false; }
    public static function canEdit(Model $record): bool { return false; }
    public static function canDelete(Model $record): bool { return false; }
    public static function canDeleteAny(): bool { return false; }
    public static function canGloballySearch(): bool { return false; }
    public static function getEloquentQuery(): Builder
    { Staff::requireView(); return OperationQueries::bound(parent::getEloquentQuery())->with('invoice:id,status,user_id,currency_code'); }
    /** Statuses that wait on staff. Unpaid waits on the customer, and In progress on the registrar. */
    public const NEEDS_STAFF=['on_hold','under_review','delayed'];
    /** Menu count uses the same statuses as the linked list. Null at zero, so the menu shows nothing. */
    public static function getNavigationBadge(): ?string
    {
        if (!Staff::can()) { return null; }
        return NavigationCount::read('requests',fn()=>OperationQueries::status(static::getEloquentQuery(),self::NEEDS_STAFF)->count());
    }
    public static function getNavigationBadgeUrl(): string { return static::getUrl('index',['filters'=>['status'=>['values'=>self::NEEDS_STAFF]]]); }
    public static function getNavigationBadgeTooltip(): ?string { $n = static::getNavigationBadge() ?? '0'; return $n.($n === '1' ? ' registrar request waits' : ' registrar requests wait').' on staff'; }
    public static function getNavigationBadgeColor(): string { return 'warning'; }
    /** Demo requests keep the Demo tag; a row whose saved data can't be read still lists. */
    public static function demo(Operation $op): bool { try { return DemoData::is($op); } catch (\Throwable) { return false; } }
    public static function getPages(): array
    { return ['index'=>ListOperations::route('/'),'view'=>ViewOperation::route('/{record}')]; }
}
