<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Paymenter\Extensions\Servers\Domains\Presentation\Missing;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
/** The History tab's table: Change, Detail, By and Time. */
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
                TextColumn::make('change')->label('Change')->wrap(),
                TextColumn::make('reason')->label('Detail')->wrap()
                    ->extraCellAttributes(['class'=>'domains-history-detail']),
                OneLine::apply(TextColumn::make('by')->label('By')->tooltip(fn(?string $state)=>OneLine::tip($state,OneLine::PERSON[1])),OneLine::PERSON),
                OneLine::apply(TextColumn::make('time')->label('Time')->sortable()->default(Missing::LABEL)
                    ->formatStateUsing(fn(string $state)=>$state===Missing::LABEL?$state:Sheet::moment($state))
                    ->color(fn($state)=>$state===Missing::LABEL?Missing::color(Missing::NO_TIME):'gray')->icon(fn($state)=>$state===Missing::LABEL?Missing::icon(Missing::NO_TIME):null)
                    ->description(fn($state)=>$state===Missing::LABEL?Missing::NO_TIME:null)),
            ])->paginated([25,50,100])->defaultPaginationPageOption(25);
    }
}
