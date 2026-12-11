<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Actions\Action;
use Filament\Tables\Table;
/** A staff table carries data-piece="table"; its empty state draws inside it. An empty staff table says so in one short line,
 * with its next step as an action. A search or filter that hid the rows says so, with Clear filters (P-TBL-10). */
final class EmptyTable
{
    /** @param ?\Closure():?string $blocked a heading that takes over, such as rows that can't be read */
    /** @param string|\Closure():string $noMatch read when the table draws, so it can name the filters applied then */
    /** @param ?Action $next the empty list's next step; the caller decides when it shows */
    public static function apply(Table $table, string $empty, string|\Closure $noMatch, ?\Closure $blocked=null, ?Action $next=null): Table
    {
        $noMatch=$noMatch instanceof \Closure?$noMatch:fn()=>$noMatch;
        $hidden=fn($livewire)=>filled($livewire->getTableSearch())||$livewire->getTable()->isFiltered();
        $blocked??=fn()=>null;
        $clear=Action::make('clear_filters')->label('Clear filters')->color('gray')->visible(fn($livewire)=>$blocked()===null&&$hidden($livewire))
            ->action(function($livewire):void {$livewire->removeTableFilters();$livewire->resetTableSearch();});
        return $table->extraAttributes(['data-piece'=>'table'],merge:true)->emptyStateHeading(fn($livewire)=>$blocked()??($hidden($livewire)?$noMatch():$empty))
            ->emptyStateActions(array_values(array_filter([$next,$clear])));
    }
}
