<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Carbon\CarbonImmutable;
use Filament\Actions\{Action,ActionGroup};
use Filament\Schemas\Components\{Component,Group,Section};
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Presentation\StaffTime;
/** The one detail page layout: a sheet of sections with a rail beside it.
 * It emits plain Filament plus domains-* class names, and data-piece on each piece's root so a walk can crop it. A skin draws the sheet from those; without one it stays stacked Filament sections. */
final class Sheet
{
    /** One width for every staff page, lists and details alike: the page fills the area beside the nav, so a detail page never leaves space a list page uses. */
    public const WIDTH=Width::Full;
    /** A rail stops at this many steps. A tab holds the rest. */
    public const RAIL_STEPS=7;
    /** @param list<Component> $sheet @param list<Component> $rail The rail drops under the sheet on narrow screens. */
    public static function split(array $sheet,array $rail,?string $key=null): Group
    {
        return Group::make([
            ...($sheet ? [Group::make($sheet)->key($key)->columnSpan(['default'=>1,'xl'=>2])->extraAttributes(['class'=>'domains-sheet','data-piece'=>'sheet'])] : []),
            Group::make($rail)->columnSpan(1)->extraAttributes(['class'=>'domains-rail','data-piece'=>'rail']),
        ])->columns(['default'=>1,'xl'=>3])->columnSpanFull()->extraAttributes(['class'=>'domains-split','data-piece'=>'split']);
    }
    /** A sheet with nothing beside it: one column, so no empty rail space. @param list<Component> $sheet */
    public static function single(array $sheet,?string $key=null): Group
    {
        return Group::make([Group::make($sheet)->key($key)->extraAttributes(['class'=>'domains-sheet','data-piece'=>'sheet'])])
            ->columnSpanFull()->extraAttributes(['class'=>'domains-split domains-split-single','data-piece'=>'split']);
    }
    /** @param list<Component> $rows @param list<Action|Component> $after Beside the title. */
    public static function section(string $title,array $rows,string|Htmlable|null $note=null,?string $key=null,array $after=[]): Section
    {
        $section=Section::make($title)->schema($rows)->description($note)->extraAttributes(['class'=>'domains-sec','data-piece'=>'section']);
        if($key!==null){$section->key($key);}
        return $after?$section->afterHeader($after):$section;
    }
    /** The one More menu a page head holds: a gray, small button with three dots, named More for screen readers. Null items are left out. @param list<Action|null> $actions */
    public static function more(array $actions): ActionGroup
    { return ActionGroup::make(array_values(array_filter($actions)))->label('More')->hiddenLabel()->icon('heroicon-o-ellipsis-horizontal')->iconSize('md')->button()->color('gray')->size('sm')->dropdownTeleport(); }
    /** Quiet by default. Pass danger for a stop. */
    public static function button(Action $action,string $color='gray'): Action
    { return $action->button()->outlined()->color($color)->size('sm'); }
    /** Every row says Edit and screen readers hear which row. The dialog keeps its own title. */
    public static function edit(Action $action,string $row): Action
    { return self::button($action->modalHeading($action->getModalHeading())->label('Edit'))->extraAttributes(['aria-label'=>'Edit '.$row]); }
    /** A button that can't run now. It stays in the tab order and says why on hover and on focus. */
    public static function blocked(string $name,string $label,string $row,string $reason): Action
    {
        return self::button(Action::make($name)->label($label)->tooltip($reason)->livewireClickHandlerEnabled(false)
            ->extraAttributes(['aria-disabled'=>'true','aria-label'=>$label.' '.$row.'. '.$reason,'class'=>'domains-blocked']));
    }
    public static function link(string $name,string $label,?string $url,bool $external=false): Action
    {
        $link=Action::make($name)->label($label)->link()->size('sm')->url($url)->visible($url!==null);
        return $external?$link->openUrlInNewTab()->icon('heroicon-m-arrow-top-right-on-square')->iconPosition('after'):$link;
    }
    /** A link drawn as a button, where a row or a section heading holds it: every action there has one look. */
    public static function go(string $name,string $label,?string $url,bool $external=false): Action
    { return self::button(self::link($name,$label,$url,$external)); }
    /** "Synced Nov 1, 2026, 2:13 AM PST": the viewer's time zone, UTC on hover. Without script it reads in the site's staff zone, named. */
    public static function moment(int|string $at,string $before=''): HtmlString
    {
        $iso=is_int($at)?gmdate('c',$at):$at;$fallback=is_int($at)?StaffTime::at($at):$at;
        try { $utc=StaffTime::utc(CarbonImmutable::parse($iso)); } catch (\Throwable) { $utc=null; }
        $time=view('domains::partials.moment',['at'=>$iso,'fallback'=>$fallback])->render();
        return new HtmlString(($before===''?'':e($before).' ').($utc===null?$time:'<span title="'.e($utc).'">'.$time.'</span>'));
    }
}
