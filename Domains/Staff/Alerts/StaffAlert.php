<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Alerts;
use App\Models\{Notification,User};
use Illuminate\Support\Facades\{DB,Log,Route,Schema};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
/** Native inbox delivery with optional retained episode receipts per recipient.
 * A notice is a title, one short fact and a link to the page that shows the next step. Steps, ids and
 * provider text stay on that page. $permission must let every recipient open the link. */
final class StaffAlert
{
    public static function send(string $title,string $body,string $route,string $permission=Staff::VIEW,?string $deliveryKey=null,array $parameters=[]): bool
    {
        // Check once per alert, never once per recipient. Older/absent native inboxes stay silent.
        if (!class_exists(Notification::class) || !Schema::hasTable('notifications')
            || !Schema::hasColumns('notifications',['user_id','title','body','url','created_at','updated_at'])) { return false; }
        if($deliveryKey!==null&&!Schema::hasTable(Audit::TABLE)){return false;}
        $url=Route::has($route)?route($route,$parameters):null;
        $complete=true;
        foreach (User::whereHas('role')->with('role')->lazyById(100) as $staff) {
            if (Staff::allows($staff,$permission)) {
                // Same native model API as NotificationHelper::sendInAppNotification, without a template render.
                try{
                    $create=static function()use($staff,$title,$body,$url):Notification {
                        $notification=Notification::create(['user_id'=>$staff->id,'title'=>$title,'body'=>$body,'url'=>$url]);
                        if(!$notification->exists){throw new \RuntimeException('Native inbox save refused.');}
                        return $notification;
                    };
                    if($deliveryKey===null){$create();continue;}
                    DB::transaction(static function()use($deliveryKey,$staff,$create):void {
                        $key=hash('sha256',$deliveryKey.'|'.$staff->id);
                        if(Audit::used($key,true)){return;}
                        Audit::append((int)$staff->id,'inbox_notice',[],$key,'inbox',(int)$staff->id);
                        $create();
                    });
                }catch(\Throwable){$complete=false;Log::warning('Staff inbox notification could not be saved.',['user_id'=>$staff->id]);}
            }
        }
        return $complete;
    }
    /** Sends after the caller's commit. A failed notice is logged and never stops the work queued behind it. */
    public static function afterCommit(\Closure $send,array $context): void
    {
        DB::afterCommit(static function()use($send,$context):void {
            try{$send();}catch(\Throwable $e){Log::warning('Staff notice could not be sent.',[...$context,'exception_class'=>$e::class]);}
        });
    }
    /** Marks this link's unread notices with these titles as read for every recipient, once their reason has ended. */
    public static function clear(string|array $titles,string $route,array $parameters=[]): void
    {
        if (!class_exists(Notification::class) || !Schema::hasTable('notifications') || !Route::has($route)) { return; }
        Notification::whereIn('title',(array)$titles)->where('url',route($route,$parameters))->whereNull('read_at')->update(['read_at'=>now()]);
    }
}
