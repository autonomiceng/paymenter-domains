<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Actions\Action;
use Filament\Tables\Columns\{Column,TextColumn};
use Filament\Tables\Table;
/**
 * An owned table with more than 4 columns, or with an optional column, gets a Columns button. The first column names the row, so it always stays.
 * Defaults must be right on their own. The browser remembers choices per table, with native Reset.
 */
final class TableColumns
{
    /** @param list<Column> $columns @param list<string> $hidden columns that start hidden */
    public static function choose(Table $table, array $columns, array $hidden=[]): Table
    {
        if (count($columns)>4 || $hidden!==[]) {
            foreach (array_values($columns) as $i=>$column) {
                $i===0?$column->toggleable(false):$column->toggleable(isToggledHiddenByDefault:in_array($column->getName(),$hidden,true));
            }
            $table->columnManagerTriggerAction(fn(Action $action)=>$action->label('Columns')->button());
        }
        return $table->columns($columns)->persistColumnsInSession(false)->extraAttributes(fn (): array => [
            'data-domains-table' => '',
            'data-domains-columns-key' => $table->getLivewire()->getTableColumnsSessionKey(),
            'x-init' => '$nextTick(() => window.domainsColumns?.($el, $wire))',
        ], merge:true);
    }
    /** A row that opens a record shows it on its identity cell, as a link (P-TBL-5): every table reads this one style. */
    public static function identity(TextColumn $column, \Closure $url): TextColumn
    { return $column->color(fn($record)=>$url($record)===null?null:'primary')->weight(fn($record)=>$url($record)===null?null:'medium')->extraAttributes(['class'=>'domains-identity'],merge:true); }
}
