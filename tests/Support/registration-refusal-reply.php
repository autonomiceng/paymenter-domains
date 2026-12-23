<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Sanitized synthetic provider fixture.
declare(strict_types=1);
$purchaseRefusal='<interface-response><RRPCode>541</RRPCode><RRPText>Data management policy violation; host ns2.provider.example is subordinate to provider.example, which does not exist yet</RRPText>'
    .'<Contacts><RegistrantEmailAddress>PRIVATE-CONTACT</RegistrantEmailAddress></Contacts><Command>PURCHASE</Command><APIType>API.NET</APIType><Language>eng</Language>'
    .'<ErrCount>1</ErrCount><errors><Err1>Validation error. Failed to create order.</Err1></errors><ResponseCount>1</ResponseCount>'
    .'<responses><response><ResponseNumber>309242</ResponseNumber><ResponseString>Validation error; failed to add; order(s)</ResponseString></response></responses>'
    .'<MinPeriod>1</MinPeriod><MaxPeriod>10</MaxPeriod><Server>TEST</Server><Site>Enom</Site><IsLockable>True</IsLockable><IsRealTimeTLD>True</IsRealTimeTLD>'
    .'<TimeDifference>+00.00</TimeDifference><ExecTime>0.01</ExecTime><Done>true</Done><TrackingKey>synthetic-tracking</TrackingKey>'
    .'<RequestDateTime>11/7/2026 6:42:36 AM</RequestDateTime><debug/></interface-response>';
// The reply each registrar gives to any paid order it did not place because of our key, account or balance.
// Enom's is its recorded sign-in refusal; no reply of Enom's to a low balance is recorded.
$accountRefusal=static fn(string $command):string=>'<interface-response><nazca/><Command>'.$command.'</Command><APIType>API</APIType><Language>eng</Language><ErrCount>1</ErrCount>'
    .'<errors><Err1>Bad User name or Password</Err1></errors><ResponseCount>1</ResponseCount><responses><response><ResponseNumber>304155</ResponseNumber>'
    .'<ResponseString>Validation error; invalid ; loginid</ResponseString></response></responses><MinPeriod/><MaxPeriod>10</MaxPeriod><Site/><Done>true</Done></interface-response>';
$codeReply=static fn(string $command,int $code):string=>json_encode(['request'=>['operation'=>$command],'reply'=>['code'=>$code,'detail'=>'synthetic']],JSON_THROW_ON_ERROR);
// Staff press Release twice, each time from the page they saw before the first press and before $meanwhile. Returns whether each press was accepted.
$releaseTwice=static function(App\Models\User $staff,Paymenter\Extensions\Servers\Domains\Models\Operation $op,Paymenter\Extensions\Servers\Domains\Contracts\Clock $clock,?Closure $meanwhile=null):array {
    Illuminate\Support\Facades\Auth::setUser($staff);$op=$op->fresh();
    expect(Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease::offered($op,$clock->now()),'Staff can release the refused order');$op=$op->fresh();
    $tickets=array_map(static fn()=>Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'release',
        Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::stamp($op,$op->domain),$clock),[1,2]);
    if($meanwhile){$meanwhile();}
    return array_map(static function(string $ticket)use($staff,$op,$clock):bool {
        try{(new Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'release',$ticket,'Synthetic account fix');return true;}
        catch(DomainException){return false;}
    },$tickets);
};
// Staff cancel and refund an order the registrar refused. Its words must hold for an order that was sent and one that never was.
$cancelAndRefund=static function(App\Models\User $staff,Paymenter\Extensions\Servers\Domains\Models\Operation $op,Paymenter\Extensions\Servers\Domains\Contracts\Clock $clock):array {
    app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);Illuminate\Support\Facades\Auth::setUser($staff);$op=$op->fresh();
    expect(Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::relevant('refund',$op),'Staff can cancel and refund the refused order');
    same(0,preg_match('/nothing went|unsent|not sent/i',Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions::refundWords($op)),'The confirm does not deny that the registrar was asked');
    $ticket=Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'refund',
        Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::stamp($op,$op->domain),$clock);
    $credit=static fn():int=>Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)App\Models\Credit::where('user_id',$op->domain->user_id)->sum('amount'));$before=$credit();
    (new Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'refund',$ticket,'Synthetic refused order');
    (new Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock))->retryPending();
    return [$op->fresh()->state,$credit()-$before];
};
