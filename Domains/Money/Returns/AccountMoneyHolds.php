<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Returns;
use App\Models\{Audit,Invoice,User};
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Money\StripeGateway;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookDiagnostics;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Presentation\Missing;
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

    /** The hold a customer reads. It names a bill only when paying that bill ends every hold on the account. */
    public static function shown(array $holds): array
    { return count($holds)===1?$holds[0]:['bill_invoice_id'=>null]+$holds[0]; }

    public static function invoiceName(int $id): string
    { return (string)(Invoice::whereKey($id)->value('number')?:'Proforma #'.$id); }

    public static function cause(array $hold): string
    {
        $invoice=self::invoiceName($hold['invoice_id']);
        return $hold['state']==='lost'?'The bank reversed the payment on '.$invoice.'.':'Payment on '.$invoice.' is under a bank dispute.';
    }

    /** Why the account is held, to follow "account is on hold". */
    public static function reason(array $hold,?\Closure $invoice=null): string
    {
        $name=($invoice??self::invoiceName(...))((int)$hold['invoice_id']);
        return $hold['state']==='open'?'while the payment on '.$name.' is disputed':'because the bank reversed the payment on '.$name;
    }

    /** The customer's refusal. AE Stripe says the open one in the same words. */
    public static function refusal(array $hold): string
    { return self::refusalWith($hold,self::invoiceName(...),fn(string $words)=>$words); }

    /** The same refusal with its invoices and the ticket linked, for a page that shows markup. */
    public static function refusalLinks(array $hold): HtmlString
    {
        $support=Missing::supportUrl();$link=fn(string $url,string $words)=>'<a class="domains-a" href="'.e($url).'">'.e($words).'</a>';
        return new HtmlString(self::refusalWith($hold,fn(int $id)=>$link(route('invoices.show',$id),self::invoiceName($id)),
            fn(string $words)=>$support===null?e($words):$link($support,$words)));
    }

    private static function refusalWith(array $hold,\Closure $invoice,\Closure $ticket): string
    {
        return 'The account is on hold '.self::reason($hold,$invoice).'. '.($hold['state']==='lost'&&$hold['bill_invoice_id']!==null
            ?'Pay '.$invoice((int)$hold['bill_invoice_id']).' or '.$ticket('open a ticket').'.':$ticket('Open a ticket').' for help.');
    }

    /** The bill whose payment lifts the hosting suspension, or null when this loss is not the account's only open dispute.
     * Another one could be what keeps the hosting suspended. */
    public static function suspensionBill(User $owner,array $hold): ?int
    {
        $unsettled=array_filter(self::disputes($owner),fn($row)=>in_array($row['state'],['open','lost'],true));
        return $hold['state']==='lost'&&count($unsettled)===1&&StripeGateway::heldServices($owner)!==[]?$hold['bill_invoice_id']:null;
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
