<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;
use App\Models\{Invoice,Order,Service,User};
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Installation\{Registry, Runtime\HookRegistration};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;

/** A short transaction records intent before native deletion can cascade a later checkout. */
final class NativeUserDeletion
{
    public const RETAINED='This customer cannot be deleted because Domains retains a domain, reservation or billing obligation for them.';
    public const BUSY='This customer cannot be deleted while their billing is being updated. Try again in a moment.';
    public const PENDING='Domain checkout is unavailable because deletion was requested for this customer. Contact support to finish the deletion.';
    public static function boot(): void
    {
        if(!HookRegistration::claim(User::getEventDispatcher(),self::class)){return;}
        User::deleting(self::deleting(...));
    }
    /** Caller already holds native users, before any holding or reservation locks. */
    public static function requireOwner(int $id): void
    {
        if(DB::table(UserDeletionSchema::TABLE)->where('user_id',$id)->lockForUpdate()->exists()) {logger()->warning('Domains customer acquisition refused after deletion was requested.',['user_id'=>$id]);throw new \DomainException(self::PENDING);}
    }
    private static function deleting(User $user): void
    {
        if(DB::transactionLevel()>1){self::refuse($user,'Customer deletion requires the outer database transaction.');}
        $write=static function()use($user):void {
            $ids=array_values(array_unique(array_filter([$user->getRawOriginal('id'),$user->id])));sort($ids,SORT_NUMERIC);
            // Owner first, as native checkout holds it before inserting its invoice. A new owner invoice then waits on this
            // row through its foreign key, so the current read below sees every invoice under any isolation level and snapshot.
            User::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            try {
                $invoices=Invoice::whereIn('user_id',$ids)->orderBy('id')->lockForUpdate()->get(['id']);
            } catch (QueryException $error) {
                if ((int)($error->errorInfo[1]??0)===1205||($error->errorInfo[0]??null)==='55P03') {
                    self::refuse($user,self::BUSY);
                }
                throw $error;
            }
            $orders=Order::whereIn('user_id',$ids)->orderBy('id')->lockForUpdate()->get(['id']);
            $services=Service::where(fn($q)=>$q->whereIn('user_id',$ids)->orWhereIn('order_id',$orders->pluck('id')))->orderBy('id')->lockForUpdate()->get();
            // Native user deletion cascades invoices. No core schema change is permitted here, so retain the owner.
            // A service sold as a domain keeps its owner too, with or without our tables.
            if($invoices->isNotEmpty()||$services->contains(fn($s)=>NativeIdentity::routed($s))){self::refuse($user,self::RETAINED);}
            $owner=(int)($user->getRawOriginal('id')??$user->id);
            // Half an install can't find this customer's domains or erase their history, so nobody goes until it is finished.
            if(Registry::installed()){
                $domains=Domain::where(fn($q)=>$q->whereIn('user_id',$ids)->orWhereIn('service_id',$services->pluck('id')))->orderBy('id')->lockForUpdate()->get(['id']);
                $operations=Operation::where(fn($q)=>$q->whereIn('domain_id',$domains->pluck('id'))->orWhereIn('service_id',$services->pluck('id')))->orderBy('id')->lockForUpdate()->get(['id']);
                if($domains->isNotEmpty()||$operations->isNotEmpty()){self::refuse($user,self::RETAINED);}
                if(!DB::table(UserDeletionSchema::TABLE)->where('user_id',$owner)->lockForUpdate()->exists()){
                    DB::table(UserDeletionSchema::TABLE)->insert(['user_id'=>$owner,'created_at'=>now()]);
                }
                \Paymenter\Extensions\Servers\Domains\Audit\Audit::eraseOwner($owner);
            }elseif(Registry::tables()!==[]){self::refuse($user,'Customer deletion is unavailable until the Domains update is finished.');}
            User::find($owner)?->properties()->whereIn('key', [...ContactDetails::REQUIRED_PROPERTIES, 'company_name', 'address2'])->delete();
        };
        if(DB::transactionLevel()===0){DB::transaction($write);}else{$write();}
    }
    private static function refuse(User $record,string $message): never
    {
        logger()->warning('Domains customer deletion refused.',['user_id'=>$record->getRawOriginal('id')]);
        if(class_exists(\Livewire\Livewire::class)&&($page=\Livewire\Livewire::current()) instanceof \App\Admin\Resources\UserResource\Pages\EditUser
            &&$page->getRecord()->is($record)&&$page->getMountedAction()?->getName()==='delete'){
            \Filament\Notifications\Notification::make()->danger()->title('Customer could not be deleted')->body($message)->send();
            throw (new \Filament\Support\Exceptions\Cancel)->rollBackDatabaseTransaction();
        }
        throw new \DomainException($message);
    }
}
