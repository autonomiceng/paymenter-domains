<?php
// Adapted from Enom 444f31c RequestsRelationManager; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{HistoryTable,StaffDomainStatus};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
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
    /** The request the head names keeps its status here, but not the reason the head already says (DomainHistory::repeatsHead).
     * @return list<array{time:?string,change:string,reason:?string,by:string,url:?string}> */
    private static function rows(Domain $domain, ?int $request, ?string $said): array
    {
        $off=DomainHistory::ordersOff($domain);
        // The renewals' attempt facts entries() read once serve every row.
        $entries=DomainHistory::entries($domain,$renewals);
        return array_map(function(Operation|array $entry)use($domain,$off,$request,$said,$renewals): array {
            $row=DomainHistory::row($entry,$domain,$off,DomainHistory::renewal($entry,$renewals));
            $sub=$row['sub']?StaffDomainStatus::sentence($row['sub']):null;
            if (DomainHistory::repeatsHead($entry,$sub,$request,$said)) { $sub=null; }
            $detail=array_filter([$row['status']['label']??null,$sub]);
            return ['time'=>$row['time']?gmdate(DATE_ATOM,$row['time']->getTimestamp()):null,'change'=>$row['event'],'reason'=>$detail===[]?null:implode(' ',array_map(StaffDomainStatus::sentence(...),$detail)),
                'by'=>$row['by'],'url'=>$entry instanceof Operation?OperationResource::getUrl('view',['record'=>$entry]):null];
        },$entries);
    }
}
