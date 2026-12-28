<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel;
use Filament\Actions\Action;
use Filament\Schemas\Components\{Actions, Component};
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Paymenter\Extensions\Servers\Domains\Admin\Support\HelpHint;
/** One sheet row: a label with an optional "?", one Value (or a line per place, lines()), and at most two native actions in the action column.
 * The page registers its actions as it always has (keys, modals, authorisation and refresh hooks are its own); the
 * row only places them. A row whose value or live state is Checking gets the waiting edge, so a page can't paint one.
 * Emits neutral domains-panel-row markup with plain Filament actions, so it reads as a stacked line without a skin.
 * Row::notice() is the page notice: the same row shape with a state and sentence instead of a label. */
class Row extends Component implements HasEmbeddedView
{
    public const MAX_ACTIONS = 2;
    protected string $kind = 'fact';
    protected ?string $help = null;
    protected ?Value $live = null;
    protected ?Value $result = null;
    protected ?Value $resultLink = null;
    /** @var ?array{string, string, ?string} */
    protected ?array $warning = null;
    protected ?string $blocked = null;
    protected ?Row $blockedBy = null;
    /** @var list<Action> */
    protected array $controls = [];
    /** @var list<array{key:string,name:string,in_use:bool,under?:?string,actions?:bool,control?:?\Illuminate\Contracts\Support\Htmlable}> */
    protected array $lines = [];
    private bool $painting = false;
    private bool $target = false;
    private bool $linked = false;
    private ?string $name = null;
    private ?string $opens = null;

    final public function __construct(protected string $rowLabel, protected Value $rowValue) {}
    public static function make(string $label, Value $value): static
    {
        if (trim($label) === '') { throw new \InvalidArgumentException('A row needs its label.'); }
        $row = app(static::class, ['rowLabel' => $label, 'rowValue' => $value]);
        $row->configure();
        return $row->key('row-'.self::slug($label));
    }
    /** A notice at the top of its section: a state and its sentence, then at most two actions. $key names it, so
     * the rows it blocks can point to it. */
    public static function notice(string $key, Value $state, ?Action $action = null): static
    {
        if ($state->kind !== 'state') { throw new \InvalidArgumentException('A notice starts with a state.'); }
        return static::makeNotice($key, $state, $action);
    }
    /** The page head already names the state, so this notice leads with its reason. */
    public static function noticeText(string $key, Value $reason, ?Action ...$actions): static
    {
        if ($reason->kind !== 'fact') { throw new \InvalidArgumentException('A text notice needs its reason.'); }
        return static::makeNotice($key, $reason, ...$actions);
    }
    private static function makeNotice(string $key, Value $value, ?Action ...$actions): static
    {
        $row = app(static::class, ['rowLabel' => '', 'rowValue' => $value]);
        $row->configure();
        $row->kind = 'notice';
        $row->key('notice-'.self::slug($key));
        return $row->actions(...array_values(array_filter($actions)));
    }
    /** The "?" after the label's last word: what the row means, at most a few sentences. Never the only copy of a step. */
    public function help(string $text): static { $this->help = trim($text) === '' ? null : $text; return $this; }
    /** The row's key on the page, the same as the customer page's, and what it opens now (DomainSheet). */
    public function named(?string $name, ?string $opens = null): static { $this->name = $name; $this->opens = $opens; return $this; }
    /** The row's native actions, as the page built them. At most two; the rest go in a "..." menu on the page. */
    public function actions(Action ...$actions): static
    {
        if (count($actions) > self::MAX_ACTIONS) { throw new \InvalidArgumentException('A row has at most '.self::MAX_ACTIONS.' actions.'); }
        // One look for every row button, outlined and small in its own colour, so no caller's button stands out. Links keep theirs.
        $this->controls = array_map(static fn (Action $action): Action => $action->isButton() ? $action->outlined()->size(\Filament\Support\Enums\Size::Small) : $action, array_values($actions));
        $this->holdBlocked();
        // The actions' key follows the row's key, so a row keyed after its actions still names them by its own key.
        return $this->schema($actions === [] ? [] : [Actions::make($this->controls)->key(fn (): string => $this->getKey(false).'-actions')]);
    }
    /** Lines in place of the value, one per place that keeps what the row names (RecordFamilies::lines): each says whether it is in use, with its own control beside it.
     * The row's actions go on the line marked 'actions'. Another line brings a link of its own as 'control', which a block on the row leaves alone. */
    public function lines(array $lines): static { $this->lines = $lines; return $this; }
    /** A change running in place: its state takes the action's place until it finishes, and nothing else moves. */
    public function running(Value $state): static { $this->live = self::needsState($state); return $this; }
    /** What the last change did, under the value, such as Failed with what failed. The value itself stays true. */
    public function result(Value $state, ?Value $link = null): static { $this->result = self::needsState($state); $this->resultLink = $link; return $this; }
    /** A fault that stops what the row says, on its own line under the value: $text ends in $place, where staff fix it, and
     * links there when $url says this reader can open it. */
    public function warning(string $text, string $place, ?string $url): static { $this->warning = [$text, $place, $url]; return $this; }
    /** Only this row's actions are blocked: $reason says so and how to clear it. It shows at the attempt (hover, focus or
     * tap), never as a standing line. */
    public function blocked(string $reason): static { $this->blocked = $reason; $this->holdBlocked(); return $this; }
    /** Every change in the section is blocked, and the section's notice says why. */
    public function blockedBy(Row $notice): static
    {
        if ($notice->kind !== 'notice') { throw new \InvalidArgumentException('A row is blocked by a notice.'); }
        $this->blockedBy = $notice;
        $this->holdBlocked();
        return $this;
    }
    public function waits(): bool { return $this->rowValue->waits() || $this->live?->waits() === true; }
    /** A row a link can land on: its own key is its id on the page, so `#<key>` reaches it. $linked marks the one the link
     * came for and brings it into view, also when SPA navigation leaves :target unset (two frames, after SPA scrolls to top). */
    public function target(bool $linked = false): static
    {
        if (!preg_match('/^[a-z][a-z0-9-]*$/', (string) $this->getKey(false))) { throw new \InvalidArgumentException('A target row needs a plain key.'); }
        $this->target = true; $this->linked = $linked;
        return $this;
    }
    /** The row's id on the page, from its full key, so rows with the same label in other sections stay apart. A target row's id is its own key. */
    public function anchor(): string
    {
        if ($this->target) { return (string) $this->getKey(false); }
        return 'domains-panel-'.trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->getKey() ?? (string) $this->getKey(false)), '-');
    }

    /** The actions this reader can use now. */
    protected function shownControls(): array
    { return $this->live !== null ? [] : array_values(array_filter($this->controls, static fn (Action $a): bool => $a->isVisible())); }
    /** The "?" text: what the row means, never a fact. */
    protected function tip(): ?string { return $this->help; }

    /** A blocked action runs nothing even when a request names it, since Filament won't mount or call a disabled action.
     * It reads as enabled only while this row paints it, so its button stays focusable. This replaces any disabled
     * condition the page set on that action. */
    private function holdBlocked(): void
    {
        if ($this->blocked === null && $this->blockedBy === null) { return; }
        foreach ($this->controls as $action) { $action->disabled(fn (): bool => !$this->painting); }
    }

    public function toEmbeddedHtml(): string
    {
        $this->painting = true;
        try { return $this->paint(); } finally { $this->painting = false; }
    }
    private function paint(): string
    {
        $shown = $this->shownControls();
        $why = $this->blocked !== null ? $this->anchor().'-why' : $this->blockedBy?->anchor();
        if ($why !== null) {
            foreach ($shown as $action) {
                // Visible, focusable and named, but it runs nothing until the cause is cleared: no link, Alpine or Livewire handler.
                $action->url(null)->alpineClickHandler('$event.preventDefault()')->livewireClickHandlerEnabled(false)->extraAttributes(['aria-disabled' => 'true', 'aria-describedby' => $why, 'class' => 'domains-panel-blocked'], merge: true);
                if ($this->blocked !== null) { $action->tooltip($this->blocked); }
            }
        }
        $tip = $this->tip();
        [$inline, $actions, $count] = $this->placed($shown);
        $places = $this->lines === [] ? null : new \Illuminate\Support\HtmlString(view('domains::management.dns-places', ['staff' => true,
            'places' => array_map(static fn (array $line): array => $line + ['control' => ($line['actions'] ?? false) && $actions !== null ? new \Illuminate\Support\HtmlString($actions) : null], $this->lines)])->render());
        if ($places !== null) { [$actions, $count] = [null, 0]; }
        return view('domains::components.panel.row', [
            'kind' => $this->kind, 'name' => $this->name, 'opens' => $why === null && $shown !== [] ? $this->opens : null, 'id' => $this->anchor(), 'linked' => $this->linked, 'label' => $this->rowLabel, 'value' => $places ?? $this->rowValue,
            'help' => $tip === null ? null : HelpHint::make($tip, 'About '.$this->rowLabel)->toHtml(),
            'live' => $this->live, 'result' => $this->result, 'resultLink' => $this->resultLink, 'warning' => $this->warning, 'waits' => $this->waits(),
            'blocked' => $this->blocked, 'why' => $this->blocked !== null ? $why : null,
            'inline' => $inline, 'actions' => $actions,
            // Two actions don't fit beside a value on a phone, so the row says how many it shows and the styles stack them.
            'count' => $count,
        ])->render();
    }
    /** Where the shown actions go: [a control drawn before the value, the action column, how many sit in that column].
     * Only a setting's switch goes before its value. @param list<Action> $shown @return array{?string, ?string, int} */
    protected function placed(array $shown): array
    { return [null, $shown === [] ? null : $this->getChildSchema()->toHtml(), count($shown)]; }
    private static function needsState(Value $value): Value
    {
        if ($value->kind !== 'state') { throw new \InvalidArgumentException('A live or result line is a state.'); }
        return $value;
    }
    private static function slug(string $text): string { return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-') ?: substr(md5($text), 0, 8); }
}
