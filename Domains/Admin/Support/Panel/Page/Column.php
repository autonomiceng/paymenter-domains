<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page;
use Filament\Support\Enums\FontFamily;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\{Builder, Model};
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{DemoTag, ListNote, OneLine};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Value;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainName;
/** One list column, as data: plain text, a domain name, or a panel Value (a state with its mark, a plain word or a
 * fact). The list type builds the Filament column, so a page can't add classes, colours or markup to a cell.
 * A row is an array (ListPage) or a saved record (RecordListPage, QueryListPage); value and text closures get it. */
final class Column
{
    private ?\Closure $value = null;
    private ?\Closure $text = null;
    private ?\Closure $searchQuery = null;
    private ?\Closure $sortQuery = null;
    private ?\Closure $link = null;
    private ?\Closure $names = null;
    private ?\Closure $more = null;
    private bool $optional = false;
    private bool $short = false;
    private bool $end = false;
    private bool $demo = false;
    private ?\Closure $demoOf = null;
    private ?\Closure $visibleWhen = null;
    private ?\Closure $act = null;
    private ?\Closure $phone = null;
    private bool $tag = true;
    private bool $fill = false;
    private bool $whole = false;
    private function __construct(public readonly string $name, public readonly string $label, public readonly string $kind, public bool $searchable = false, public bool $sortable = false) {}
    /** Plain text that stays complete: the row's own field, or what $text returns for the row. @param ?\Closure(array|Model):?string $text */
    public static function text(string $name, string $label, ?\Closure $text = null): self { $c = new self($name, $label, 'text'); $c->text = $text; return $c; }
    /** A note: the step a row needs as one short clause (ListNote), last by default, shortening with '...'. */
    public static function note(string $name, string $label, \Closure $text): self { $c = new self($name, $label, 'note'); $c->text = $text; return $c; }
    /** A domain name: one line up to the cap, then cut in the middle so the TLD stays (DomainName::cell). A demo record shows its Demo tag. */
    public static function domain(string $name, string $label, bool $demoTag = true): self { $c = new self($name, $label, 'domain'); $c->tag = $demoTag; return $c; }
    /** On a phone the domain name shows in full, wrapping inside the same width, instead of being cut in the middle. */
    public function whole(): self { $this->whole = true; return $this; }
    /** A value from the row, drawn by the Value piece; null leaves the cell empty. The cell's state is the value's word,
     * so a reader or a test reads the word the mark stands beside. @param \Closure(array|Model):?Value $value */
    public static function value(string $name, string $label, \Closure $value): self { $c = new self($name, $label, 'value'); $c->value = $value; return $c; }
    /** Expand a summary in place. This cell owns its click instead of following the record link. */
    public function expand(\Closure $lines): self { $this->more = $lines; return $this; }
    /** Search matches this column. On a saved-record list, $query narrows the query itself, for a column that is not a
     * plain field (a customer's name). @param ?\Closure(Builder,string):Builder $query */
    public function searchable(?\Closure $query = null): self { $this->searchable = true; $this->searchQuery = $query; return $this; }
    /** @param ?\Closure(Builder,string):Builder $query orders a saved-record list by something that is not a plain field;
     * it gets the query and 'asc' or 'desc' */
    public function sortable(?\Closure $query = null): self { $this->sortable = true; $this->sortQuery = $query; return $this; }
    /** Where the cell opens, such as the request a note names; null opens the row's own link.
     * @param \Closure(array|Model):?string $link */
    public function link(\Closure $link): self { $this->link = $link; return $this; }
    /** The request a note names, so its clause reads "Request #N needs a check". @param \Closure(array|Model):?int $request */
    public function names(\Closure $request): self { $this->names = $request; return $this; }
    /** A text cell that holds a person's name or email: one line, cut at the end past about 24 characters (OneLine::PERSON). */
    public function person(): self { $this->short = true; return $this; }
    /** A demo record shows its Demo tag after this plain text, as it does on a domain name. */
    /** The Demo tag beside the cell's first line when the record $of returns for the row is demo data, such as the account a TLD row belongs to. */
    public function demoOf(\Closure $of): self { $this->demoOf = $of; return $this; }
    public function demo(): self { $this->demo = true; return $this; }
    /** Money and counts: right aligned, tabular and never cut. */
    public function end(): self { $this->end = true; return $this; }
    /** Staff can show it from the Columns menu; it starts hidden. */
    /** Shown while $show says so, read on every render, such as a column only readers with a grant see. */
    public function visibleWhen(\Closure $show): self { $this->visibleWhen = $show; return $this; }
    /** A note that says what staff must do, marked amber on the rows where $act returns true. */
    public function actWhen(\Closure $act): self { $this->act = $act; return $this; }
    /** The few words a phone shows for a note there, where the pinned first column leaves it half the screen; null keeps the note. @param \Closure(array|Model):?string $words */
    public function phone(\Closure $words): self { $this->phone = $words; return $this; }
    public function optional(): self { $this->optional = true; return $this; }
    /** This column takes the table's spare width and the others size to their content, so a list with few
     * columns doesn't spread them across a wide page. */
    public function fill(): self { $this->fill = true; return $this; }
    public function fills(): bool { return $this->fill; }
    public function isOptional(): bool { return $this->optional; }
    private bool $inPlace = false;
    public function inPlace(): self { $this->inPlace = true; return $this; }
    public function keepsPosition(): bool { return $this->inPlace; }
    public function isNote(): bool { return $this->kind === 'note'; }
    private function nameCell(TextColumn $column): TextColumn
    {
        $name = OneLine::apply($column->fontFamily(FontFamily::Mono)->formatStateUsing(static fn (?string $state): ?HtmlString => $state === null ? null : DomainName::cell($state)), OneLine::NAME);
        if ($this->whole) { $name->extraAttributes(['class' => 'domains-name-whole'], merge: true); }
        return $this->tag ? DemoTag::apply($name) : $name;
    }
    /** A note shows one clause and may be cut; its full text is the cell's title, so a mouse hover reads it as focus does. */
    private function noted(TextColumn $column): TextColumn
    {
        $column->extraAttributes(static fn (mixed $state): array => filled($state) ? ['title' => (string) $state] : [], merge: true);
        $act = $this->act; return $act === null ? $column : $column->extraAttributes(static fn (array|Model $record): array => \Paymenter\Extensions\Servers\Domains\Admin\Support\StatusMark::note((bool) $act($record)), merge: true);
    }
    private function tagged(TextColumn $column): TextColumn { return $this->demo ? DemoTag::apply($column) : $column; }
    private function valueOf(array|Model $record): ?Value
    {
        $value = ($this->value)($record);
        if ($value !== null && !$value instanceof Value) { throw new \UnexpectedValueException('A value column returns a Value or null.'); }
        return $this->demoOf === null ? $value : $value?->tagged(DemoTag::tag(($this->demoOf)($record)));
    }
    public function queries(): bool { return $this->searchQuery !== null || $this->sortQuery !== null; }
    /** Built by the list type only. */
    public function toColumn(): TextColumn
    {
        $column = TextColumn::make($this->name)->label($this->label)->extraCellAttributes(['data-label'=>$this->label]);
        // Filament passes a query closure its arguments by name, so the page's closure is called with them in order.
        $sort = $this->sortQuery;$find = $this->searchQuery;
        $column->sortable($this->sortable, $sort === null ? null : static fn (Builder $query, string $direction): Builder => $sort($query, $direction));
        if ($this->searchable) { $column->searchable(query: $find === null ? null : static fn (Builder $query, string $search) => $find($query, $search)); }
        if ($this->visibleWhen !== null) { $show = $this->visibleWhen; $column->visible(static fn (): bool => (bool) $show()); }
        if ($this->link !== null) { $link = $this->link; $column->url(static fn (array|Model $record): ?string => $link($record)); }
        // An empty cell is not a link: a link with no words gives a keyboard stop with no name.
        $column->disabledClick($this->more !== null ? true : static fn (mixed $state): bool => blank($state));
        if ($this->end) { $column->alignEnd()->extraAttributes(['class' => 'domains-money domains-nowrap'], merge: true); }
        return match ($this->kind) {
            'domain' => $this->nameCell($column),
            // The state stays the full note; the cell shows it as one short clause. A note that opens a link draws as one (P-ACT-1).
            'note' => $this->noted(OneLine::apply($column->color(fn (array|Model $record): ?string => $this->link !== null && ($this->link)($record) !== null ? null : 'gray')->state(fn (array|Model $record): ?string => ($this->text)($record))
                ->formatStateUsing(function (?string $state, array|Model $record): string|HtmlString|null {
                    $clause = ListNote::clause($state, $this->names === null ? null : ($this->names)($record)); $words = $this->phone === null ? null : ($this->phone)($record);
                    return $words === null ? $clause : new HtmlString('<span data-domains-wide>'.e($clause).'</span><span data-domains-phone>'.e($words).'</span>');
                }), OneLine::NOTE)),
            'value' => $column->state(fn (array|Model $record): ?string => $this->valueOf($record)?->word)
                // Our own escaped piece markup, passed as Htmlable: Filament's sanitizer would drop its data-* markers.
                ->formatStateUsing(function (array|Model $record): HtmlString {
                    $value = (string) $this->valueOf($record)?->toHtml();
                    $more = $this->more === null ? [] : ($this->more)($record);
                    if (!$more) { return new HtmlString($value); }
                    return new HtmlString('<details class="domains-cell-details"><summary>'.$value.'</summary>'.implode('<br>', array_map('e', $more)).'</details>');
                }),
            default => $this->tagged(OneLine::apply($this->text === null ? $column : $column->state(fn (array|Model $record): ?string => ($this->text)($record)),
                $this->short ? OneLine::PERSON : OneLine::LINE)->extraAttributes(fn (mixed $state): array => $this->short && filled($state) ? ['title' => (string) $state] : [], merge: true)),
        };
    }
}
