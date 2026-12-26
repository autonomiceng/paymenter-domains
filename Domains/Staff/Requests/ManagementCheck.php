<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\{RequestStatus,StaffTime};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeRequest, ManagementReadRecovery};
/** The latest registrar read of a DNS, nameserver or contact change, in staff words. The toast, notice and History share it. */
final class ManagementCheck
{
    public const CONFIRMED='Registrar checked';
    public const UNCONFIRMED='Still unconfirmed';
    /** A status read can't recover an email acceptance the send's own reply never saved. */
    public const EMAIL="We can’t confirm the auth code email was sent, so ask the customer if it arrived.";
    /** @return ?array{title:string,at:int,detail:string,body:string,confirmed:bool} Null for other requests or before any read. */
    public static function words(Operation $op): ?array
    {
        try{
            if(!ChangeRequest::is($op)){return null;}
            $read=ManagementReadRecovery::latest($op);
            if(!is_string($read['at']??null)){return null;}
            $at=(new \DateTimeImmutable($read['at']))->getTimestamp();
        }catch(\Throwable){return null;}
        $email=$op->action==='auth_code_email';
        $confirmed=$op->state==='succeeded';$failed=$op->state==='rejected';$lost=$email&&($op->managementAttempt()?->ack['email_accepted']??null)!==true;
        $detail=match(true){$confirmed=>$email?'The registrar accepted the request to email the auth code.':'The change is confirmed.',$failed=>Labels::operationReason($op)??RequestStatus::REFUSED.' The customer can try again.',$lost=>self::EMAIL,
            default=>'The latest check didn’t confirm this change.'};
        return ['title'=>$confirmed?self::CONFIRMED:($failed?RequestStatus::SET['failed'][0]:self::UNCONFIRMED),'at'=>$at,'detail'=>$detail,'body'=>'Checked '.StaffTime::at($at).'. '.$detail,'confirmed'=>$confirmed];
    }
}
