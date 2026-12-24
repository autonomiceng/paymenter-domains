<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\View\TablesRenderHook;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
/** The account and years choices and column help on TLDs & pricing. */
final class SellToolbar
{
    public static function boot(): void
    {
        if(!HookRegistration::claim(FilamentView::getFacadeRoot(),self::class)){return;}
        FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_SEARCH_BEFORE,static fn():string=>view('domains::admin.sell-toolbar',['page'=>Livewire::current()])->render(),WhatYouSell::class);
        // The Columns checkboxes use the same labels. Only the table header gets the help button.
        FilamentView::registerRenderHook(TablesRenderHook::HEADER_CELL,static function(array $data):string {
            $column=$data['column'];
            if(($tip=$column->getHeaderTooltip())===null){return '';}
            $label=$column->getLabel();
            $attributes=$column->getExtraHeaderAttributeBag()->class(['fi-ta-header-cell','fi-ta-header-cell-'.str($column->getName())->camel()->kebab(),'fi-grouped','fi-align-end']);
            return '<th scope="col" '.$attributes.'>'.HelpHint::beside(e($label),$tip,'About '.$label).'</th>';
        },WhatYouSell::class);
    }
}
