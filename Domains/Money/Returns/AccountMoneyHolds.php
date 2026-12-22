<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use App\Models\{Audit,Invoice,User};
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookDiagnostics;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;

/** Account-wide dispute holds are read live; staff release only the named dispute. */
final class AccountMoneyHolds
{
    private const PREFIX='domains_dispute_release:';
    public const CUSTOMER_UNAVAILABLE="We couldn't check your account. Try again later or open a ticket.";
    public const UNAVAILABLE='Card dispute checks are unavailable. Update the paired payment and domain extensions.';
    public static function key(string $dispute): string { return hash('sha256',$dispute); }

    /** No remote reads or recovery scan. An older gateway pair cannot provide account disputes. */
    public static function disputes(User $owner): array
    {
        try { $rows=StripeGateway::disputes($owner); }
        catch (\Throwable) {
            HookDiagnostics::unavailable('Account dispute holds',self::UNAVAILABLE,['Account dispute read']);
            throw new \DomainException(self::UNAVAILABLE);
        }
        if($rows===null){
            HookDiagnostics::unavailable('Account dispute holds',self::UNAVAILABLE,['Account dispute read']);
            return [];
        }
        return $rows;
    }

    public static function open(User $owner,?array $disputes=null): array
    {
        $rows=array_filter($disputes??self::disputes($owner),fn($row)=>in_array($row['state'],['open','lost'],true));
        if(!$rows){return [];}
        $keys=$owner->properties()->whereIn('key',array_map(fn($row)=>self::PREFIX.self::key($row['dispute']),$rows))->pluck('key')->all();
        return array_values(array_filter($rows,fn($row)=>!in_array(self::PREFIX.self::key($row['dispute']),$keys,true)));
    }

    public static function invoiceName(int $id): string
    { return (string)(Invoice::whereKey($id)->value('number')?:'Proforma #'.$id); }

    public static function cause(array $hold): string
    {
        return 'Payment on '.self::invoiceName($hold['invoice_id']).($hold['state']==='lost'?' was lost to':' is under').' a bank dispute.';
    }

    public static function refusal(array $hold): string
    {
        $invoice=self::invoiceName($hold['invoice_id']);
        if($hold['state']==='open'){return 'Your account is on hold. Your bank is disputing the payment on '.$invoice.'. Open a ticket.';}
        return 'Your account is on hold. The payment on '.$invoice.' was reversed due to a dispute by your bank.'
            .($hold['bill_invoice_id']!==null?' Pay '.self::invoiceName($hold['bill_invoice_id']).' or open a ticket.':' Open a ticket.');
    }

    public static function released(User $owner,string $dispute): ?array
    {
        $key=self::key($dispute);
        $property=$owner->properties()->where('key',self::PREFIX.$key)->first();
        if(!$property){return null;}
        $by=User::find((int)$property->value)?->name;
        return ['state'=>'released','at'=>$property->created_at->timestamp,'by'=>$by];
    }

    public static function release(User $actor,int $customer,string $key): void
    {
        OperationClaims::outside();
        FreshTransaction::run(function()use($actor,$customer,$key):void {
            $users=User::whereIn('id',[$customer,$actor->id])->orderBy('id')->lockForUpdate()->get();
            $staff=$users->firstWhere('id',$actor->id);$staff?->setRelation('role',$staff->role()->lockForUpdate()->first());
            StaffOperationReview::requirePermission($staff,'release',null);
            $owner=$users->firstWhere('id',$customer);
            $hold=$owner?collect(self::open($owner))->first(fn($row)=>hash_equals(self::key($row['dispute']),$key)):null;
            if(!$hold){throw new \DomainException('Hold is no longer active. Reload the page.');}
            $owner->properties()->create(['key'=>self::PREFIX.$key,'name'=>'Dispute hold release','value'=>(string)$actor->id]);
            Audit::create(['user_type'=>$actor->getMorphClass(),'user_id'=>$actor->id,'event'=>'account_money_hold_released',
                'auditable_type'=>(new Invoice)->getMorphClass(),'auditable_id'=>$hold['invoice_id'],'old_values'=>[],
                'new_values'=>['account_id'=>$customer,'dispute_key'=>$key],'url'=>url('/admin/invoices/'.$hold['invoice_id'])]);
        });
    }
}
