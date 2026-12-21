<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
use App\Models\Notification;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
require_once __DIR__.'/Support/ConsumerFixtures.php';
use Paymenter\Extensions\Servers\Domains\Tests\ConsumerFixtures as Fixtures;
\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
$viewer=staffUser([Staff::VIEW]);
$other=staffUser(['admin.invoices.update']);
$op=$held('staff-notice-placeholder.com');
$url=OperationResource::getUrl('view',['record'=>$op->id]);
$inbox=fn()=>Notification::where('url',$url)->orderBy('id')->get();
same(0,$inbox()->count(),'No action has happened yet');
$key=$ticket($op,'release');
$run($op,'release',$key);
foreach([$staff,$viewer] as $recipient){
    same(1,$inbox()->where('user_id',$recipient->id)->count(),'Release creates one request-link notice per permitted recipient');
}
commerceReject(fn()=>$run($op->fresh(),'release',$key));
same(1,$inbox()->where('user_id',$viewer->id)->count(),'A consumed review ticket cannot send another notice');
Fixtures::runStaffAction((int)$staff->id,'request:'.$op->id,'hold','Reviewed current evidence');
$run($op->fresh(),'release');
$run($op->fresh(),'hold');
$run($op->fresh(),'refund');
$notices=$inbox();\Illuminate\Support\Facades\Auth::setUser($viewer);
foreach([$staff,$viewer] as $recipient){
    $rows=$notices->where('user_id',$recipient->id)->values();
    same(array_column(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewHistory::rows($op->fresh()),'event'),$rows->pluck('title')->all(),
        'Every completed action has its own bell item, including repeat holds, named as the request History names it');
    foreach($rows as $notice){
        same(1,substr_count($notice->title.' '.$notice->body,$op->domain->domain),'Notice identifies the domain once');
        expect(str_contains($notice->body,trim($staff->first_name.' '.$staff->last_name)),'Notice identifies the actor');
        same($url,$notice->url,'Notice links to the exact request');
    }
}
// Confirming a new account's order names the domain once too.
\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationNotices::completed($op->fresh(),$op->domain,['key'=>'confirm','action'=>'release','actor_name'=>'Ada Admin','before'=>['reason'=>'new_account_review_required']]);
$confirmed=$inbox()->where('user_id',$viewer->id)->last();
same([1,1],[substr_count($confirmed->title.' '.$confirmed->body,$op->domain->domain),substr_count($confirmed->body,'Ada Admin')],'A confirmation says the domain and who once');
same(0,$notices->where('user_id',$other->id)->count(),'Staff without domain view rights receive no request details');
same(0,$notices->where('user_id',$user->id)->count(),'The customer receives no staff action notice');
echo "Staff action bell notices: exact request, actor, repeated actions, consumed ticket and recipient permissions passed.\n";
$nativeSuccessful=true;
