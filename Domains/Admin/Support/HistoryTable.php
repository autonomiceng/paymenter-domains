<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\{HtmlString,Str};
use Paymenter\Extensions\Servers\Domains\Presentation\Missing;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
/** The History tab's table: Time, Change, Detail, By. A row with a url opens its request, named in `about`, the first words of its Detail. */
final class HistoryTable
{
    /** @param \Closure():?array $read Null means the saved history can't be read. */
    public static function apply(Table $table,\Closure $read,string $empty='No changes yet'): Table
    {
        $saved=false;$read=function()use(&$saved,$read):?array {return $saved===false?($saved=$read()):$saved;};
        // Unreadable history says so and nothing else.
        return EmptyTable::apply($table,$empty,'No changes match',fn()=>$read()===null?DomainDecisions::UNREADABLE:null)
            ->searchable()->searchPlaceholder('Search changes')->defaultSort('time','desc')
            ->records(function(?string $search,?string $sortDirection,array $filters,int $page,int $recordsPerPage)use($read): LengthAwarePaginator {
                $rows=collect($read()??[])
                    ->filter(fn(array $r)=>blank($search)||Str::contains($r['change'].' '.$r['reason'].' '.$r['by'],$search,true))
                    ->filter(fn(array $r)=>blank($filters['by']['value']??null)||$r['by']===$filters['by']['value']);
                if($sortDirection==='asc'){$rows=$rows->reverse();}
                return new LengthAwarePaginator($rows->forPage($page,$recordsPerPage),$rows->count(),$recordsPerPage,$page);
            })
            ->filters([SelectFilter::make('by')->label('By')->options(fn()=>collect($read()??[])->pluck('by','by')->filter()->sort()->all())])
            ->columns([
                OneLine::apply(TextColumn::make('time')->label('Time')->sortable()->default(Missing::LABEL)
                    ->formatStateUsing(fn(string $state)=>$state===Missing::LABEL?$state:Sheet::moment($state))
                    ->color(fn($state)=>$state===Missing::LABEL?Missing::color(Missing::NO_TIME):'gray')->icon(fn($state)=>$state===Missing::LABEL?Missing::icon(Missing::NO_TIME):null)
                    ->description(fn($state)=>$state===Missing::LABEL?Missing::NO_TIME:null)),
                // A change is a short event name: one complete line, so a narrow screen scrolls the table instead.
                OneLine::apply(TextColumn::make('change')->label('Change')),
                // Long text: Detail wraps to 2 lines at a readable width. Longer text is on hover, so a next step stays reachable.
                TextColumn::make('reason')->label('Detail')->wrap()->lineClamp(2)->placeholder('None')
                    ->formatStateUsing(fn(string $state,array $record)=>($record['about']??null)===null?$state:new HtmlString('<span class="domains-link">'.e($record['about']).'</span>'.e(substr($state,strlen($record['about'])))))
                    ->tooltip(fn($state)=>OneLine::tip($state,88))->extraCellAttributes(['class'=>'domains-history-detail']),
                TextColumn::make('by')->label('By'),
            ])->recordUrl(fn(array $record)=>$record['url']??null)->paginated([25,50,100])->defaultPaginationPageOption(25);
    }
}
