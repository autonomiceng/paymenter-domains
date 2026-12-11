<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel;
use Filament\Actions\Action;
use Filament\Schemas\Components\Actions;
use Paymenter\Extensions\Servers\Domains\Presentation\Plain;
/** A setting: the same row as Row, for values someone chooses. A reader with no control here sees the plain value.
 * A switch is the page's own native action drawn as a toggle, right before the On or Off it sets (Ilya, Nov 14, 2026),
 * so the word and the switch read together and can't disagree. A second control stays in the action column. */
final class SettingsRow extends Row
{
    protected string $kind = 'setting';
    private ?bool $on = null;

    /** An on or off setting that takes effect in place. $switch is the page's action that flips it. */
    public static function toggle(string $label, bool $on, Action $switch, ?string $sub = null): self
    {
        $row = self::make($label, Value::plain($on ? Plain::On : Plain::Off, $sub));
        $row->on = $on;
        return $row->actions($switch);
    }
    public function actions(Action ...$actions): static
    {
        if ($this->on !== null && count($actions) !== 1) { throw new \InvalidArgumentException('A switch row has one control: its switch.'); }
        return parent::actions(...$actions);
    }
    /** The one control a switch row may have after its switch, such as a link that changes what the switch uses. */
    public function also(Action $action): self
    {
        if ($this->on === null || ($switch = $this->controls[0] ?? null) === null) { throw new \LogicException('Only a switch row takes a control after its switch.'); }
        return parent::actions($switch, $action);
    }
    /** The switch goes before the value; any other control stays in the action column. */
    protected function placed(array $shown): array
    {
        if ($this->on === null || ($switch = $this->controls[0] ?? null) === null) { return parent::placed($shown); }
        // Both controls stay in the row's one actions component, so each request names it as before; only where
        // each one is drawn changes. Reading the component's actions binds them to it first.
        $group = $this->getChildSchema()->getComponents(withHidden: true)[0] ?? null;
        $bound = $group instanceof Actions ? $group->getChildSchema()->getComponents() : [];
        $rest = array_values(array_filter($shown, static fn (Action $a): bool => $a !== $switch));
        $draw = static fn (array $actions): string => '<div class="fi-sc-actions"><div class="fi-ac">'.implode('', array_map(static fn (Action $a): string => $a->toHtml(), $actions)).'</div></div>';
        $inline = in_array($switch, $shown, true) && in_array($switch, $bound, true) ? $draw([$switch]) : null;
        $column = $rest === [] ? null : $draw(array_values(array_filter($bound, static fn ($a): bool => in_array($a, $rest, true))));
        return [$inline, $column, count($rest)];
    }
    public function toEmbeddedHtml(): string
    {
        if ($this->on !== null && ($switch = $this->controls[0] ?? null) !== null) {
            $why = $this->blocked !== null ? $this->anchor().'-why' : $this->blockedBy?->anchor();
            $switch->view('domains::components.panel.switch', ['on' => $this->on, 'name' => $this->rowLabel, 'why' => $why, 'reason' => $this->blocked]);
        }
        return parent::toEmbeddedHtml();
    }
}
