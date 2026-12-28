<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Concerns;
use Filament\Actions\{Action, ActionGroup, BulkAction, BulkActionGroup};
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{EmptyTable, Sheet, TableColumns};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{Column, Filter, Section};
/** What both list types share: the head, any notices, then the standard table. The page supplies notices, columns,
 * filters, the empty line and its bulk actions as data; search, sort, paging, the empty state, the column menu and the row link belong to
 * the type. */
trait BuildsList
{
    use RendersType;
    use InteractsWithTable;
    final protected function tabNamesPage(): bool { return true; }
    /** @return list<Column> */
    abstract protected function columns(): array;
    /** @return list<Filter> */
    protected function filters(): array { return []; }
    /** One short line for a list that never had rows, then what a search or filter that hid every row says:
     * ['No nameserver templates', 'No nameserver templates match']. Without the second, the list type's own line shows. The next step
     * is emptyAction(), never a line. @return array{0:string,1?:string} */
    abstract protected function emptyLine(): array;
    /** Native bulk actions on the rows staff tick. Each checks its own permission when it runs. @return list<BulkAction> */
    protected function bulkActions(): array { return []; }
    /** Native actions at the end of each row: at most two, then a menu. Each checks its own permission and
     * gets the row. @return list<Action|ActionGroup> */
    protected function recordActions(): array { return []; }
    /** The one next step an empty list offers, as a native action; the page decides when it shows. */
    protected function emptyAction(): ?Action { return null; }
    /** The search box's words, when the list is searchable. */
    protected function searchLabel(): ?string { return null; }
    /** Above the table, rows that say where the list stands, such as the default the templates below it feed. Each
     * section holds rows (Row, SettingsRow). @return list<Section> */
    protected function summary(): array { return []; }
    /** Above the table, only while something needs saying: each section opens with a notice, or holds the steps it
     * asks for as a trace. @return list<Section> */
    protected function notices(): array { return []; }
    /** Below the table and closed until staff open it: what happens by itself to the rows above. Each section holds
     * rows, and its note is the last line inside. @return list<Section> */
    protected function help(): array { return []; }
    final public function content(Schema $schema): Schema
    {
        $notices = self::sectionsOnly($this->notices(), 'Above a list');
        foreach ($notices as $section) {
            $first = $section->rows[0] ?? null;
            if (!$section->hasTrace() && !($first instanceof \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Row && Section::isNotice($first))) { throw new \InvalidArgumentException('A section above a list opens with a notice or holds steps.'); }
        }
        $summary = self::sectionsOnly($this->summary(), 'The summary above a list');
        foreach ($summary as $section) { if ($section->hasTrace() || $section->hasPartial()) { throw new \InvalidArgumentException('The summary above a list holds rows only.'); } }
        return $schema->components([
            ...($summary === [] ? [] : [Sheet::single(array_map(static fn (Section $s) => $s->toSchema(), $summary), 'list-summary')]),
            ...($notices === [] ? [] : [Sheet::single(array_map(static fn (Section $s) => $s->toSchema(), $notices), 'list-notices')]),
            EmbeddedTable::make(),
            ...array_map(static fn (Section $s) => Sheet::single([Sheet::section($s->title, $s->rows, null, $s->key)->footer($s->note)->collapsed()], 'list-help'), self::sectionsOnly($this->help(), 'The help below a list')),
        ]);
    }
    /** @return array{0:list<Column>,1:list<Filter>} */
    private function listParts(): array
    {
        $columns = array_values($this->columns());$filters = array_values($this->filters());
        foreach ($columns as $c) { if (!$c instanceof Column) { throw new \InvalidArgumentException('A list column is a Column.'); } }
        foreach ($filters as $f) { if (!$f instanceof Filter) { throw new \InvalidArgumentException('A list filter is a Filter.'); } }
        if ($columns === []) { throw new \InvalidArgumentException('A list has at least one column.'); }
        // Move notes to the end unless the page places the next step beside its status.
        $notes = array_filter($columns, static fn (Column $c): bool => $c->isNote() && !$c->keepsPosition());
        return [[...array_values(array_diff_key($columns, $notes)), ...array_values($notes)], $filters];
    }
    /** @param list<Column> $columns @param list<Filter> $filters @param \Closure(array|Model):?string $url where a row opens */
    private function standardTable(Table $table, array $columns, array $filters, string $noMatch, \Closure $url): Table
    {
        // The no-match line is read when the table draws, so a filter applied after the table was built names itself.
        $empty = $this->emptyLine()[0];$fallback = $noMatch;$noMatch = fn (): string => $this->emptyLine()[1] ?? $fallback;
        $bulk = array_values($this->bulkActions());
        foreach ($bulk as $action) { if (!$action instanceof BulkAction) { throw new \InvalidArgumentException('A bulk action is a native Filament bulk action.'); } }
        $built = array_map(static fn (Column $c) => $c->toColumn(), $columns);
        // With a column that takes the spare width, the others shrink to their content and keep it on one line.
        if (array_filter($columns, static fn (Column $c): bool => $c->fills()) !== []) {
            foreach ($columns as $i => $c) { if (!$c->fills()) { $built[$i]->width('1%')->extraAttributes(['class' => 'domains-nowrap'], merge: true); } }
        }
        // The identity cell is the row's link; the other cells stay plain.
        if (!$columns[0]->isNote()) { TableColumns::identity($built[0], $url); }
        $hidden = array_values(array_map(static fn (Column $c): string => $c->name, array_filter($columns, static fn (Column $c): bool => $c->isOptional())));
        $table = TableColumns::choose(EmptyTable::apply($table, $empty, $noMatch, next: $this->emptyAction()), $built, $hidden)
            ->filters(array_map(static fn (Filter $f) => $f->toFilter(), $filters))
            ->paginated([25, 50, 100])->defaultPaginationPageOption(25)->recordUrl($url);
        $row = array_values($this->recordActions());
        foreach ($row as $action) { if (!$action instanceof Action && !$action instanceof ActionGroup) { throw new \InvalidArgumentException('A row action is a native Filament action.'); } }
        if (count($row) > 2) { throw new \InvalidArgumentException('A row has at most two actions; the rest go in an ActionGroup.'); }
        if ($row !== []) { $table->recordActions($row); }
        if ($bulk !== []) { $table->toolbarActions([BulkActionGroup::make($bulk)->label('Selected')]); }
        $label = $this->searchLabel();
        return $label === null ? $table : $table->searchPlaceholder($label);
    }
}
