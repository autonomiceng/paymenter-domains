<?php
// Adapted from Enom 444f31c RequestsRelationManager; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\HistoryTable;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainHistory, StaffDomainStatus};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/** History: registrar requests, staff renewal changes and customer auto-renew changes, newest first. */
class RequestsRelationManager extends RelationManager
{
    protected static string $relationship = 'operations';
    protected static ?string $title = 'History';
    protected static bool $isLazy = false;
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool { return Staff::can(); }
    /** The request the domain page head names, and the head's words, passed by the page (ViewDomain::getRelationManagers).
     * Reactive: the page keeps this tab mounted, so each page render passes the current head again. The browser cannot set them. */
    #[\Livewire\Attributes\Reactive]
    public ?int $headRequest=null;
    #[\Livewire\Attributes\Reactive]
    public ?string $headSaid=null;
    public function table(Table $table): Table
    {
        Staff::requireView();
        $domain=$this->getOwnerRecord();
        return HistoryTable::apply($table,fn()=>self::rows($domain,$this->headRequest,$this->headSaid),'No history yet')->heading(null)->recordAction(null);
    }
    /** DomainHistory::rows() as table rows: Detail gives the request, its status and the reason, and the row opens that request.
     * @return list<array{time:?string,change:string,about:?string,reason:?string,by:string,url:?string}> */
    private static function rows(Domain $domain, ?int $request, ?string $said): array
    {
        return array_map(static function(array $row): array {
            $detail=array_filter([$row['status']['label']??null,$row['sub']]);
            return ['time'=>$row['time']?gmdate(DATE_ATOM,$row['time']->getTimestamp()):null,'change'=>$row['event'],'about'=>$row['about'],
                'reason'=>implode('. ',array_filter([$row['about'],implode(' ',array_map(StaffDomainStatus::sentence(...),$detail))]))?:null,'by'=>$row['by'],
                'url'=>$row['request']===null?null:OperationResource::getUrl('view',['record'=>$row['request']])];
        },DomainHistory::rows($domain,DomainHistory::entries($domain),$request,$said));
    }
}
