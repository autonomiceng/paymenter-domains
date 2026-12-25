<?php
// The states in which we hold a name and the ICANN expiry notices each must get, and the check that sends them.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Needs Support/reminders.php and $enable() first.
use App\Models\InvoiceTransaction;
use Illuminate\Support\Facades\{DB,Mail};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
$table=static fn(string $name,int $id,array $values)=>DB::table($name)->where('id',$id)->update($values);
$policy=static fn($d,array $values)=>$d->update(['renewal_policy'=>[...$d->renewal_policy,...$values]]);
$orders=static fn(bool $on)=>DB::table('domains_accounts')->where('server_id',$tlds[0]->server_id)->update(['processing_enabled'=>$on]);
$price=static fn(mixed $value)=>DB::table('domains_tlds')->where('server_id',$tlds[0]->server_id)->where('tld','com')->update(['catalogue_retained_annual_retail'=>$value]);
$retail=DB::table('domains_tlds')->where('server_id',$tlds[0]->server_id)->where('tld','com')->value('catalogue_retained_annual_retail');
// Days before expiry (2027-10-18) => the notice: plain, complimentary, expired or none. Days 60 and 1 never send the plain one.
$required=[60=>null,30=>'plain',7=>'plain',1=>null,-3=>'expired'];
$paid=[30=>null,7=>null]+$required; // A late renewal still in progress keeps the expired notice.
$none=array_fill_keys(array_keys($required),null);
// State => [with a renewal invoice, how to reach it, what goes out]. adoption-confirm-test covers a "do not renew" import.
$states=[
    'suspended'=>[true,fn($d)=>$table('services',$d->service_id,['status'=>'suspended']),$required],
    'cancelled'=>[false,fn($d)=>$table('services',$d->service_id,['status'=>'cancelled']),$required],
    'held'=>[true,fn($d,$bill,$op)=>$op->update(['state'=>'held']),$required],
    'unknown-price'=>[false,fn()=>$price(null),$required],
    // No invoice, and none on its way: Registrar requests are off. One that is on its way is named in reminder-safety-test.
    'missing-invoice'=>[false,fn()=>$orders(false),$required],
    'invalid-invoice'=>[true,fn($d,$bill)=>$table('invoice_items',(int)$bill->items()->sole()->id,['price'=>'99.00']),$required],
    'renewal-paused'=>[true,fn($d)=>$policy($d,['automatic_spend_paused'=>true]),$required],
    'payment-processing'=>[true,fn($d,$bill,$op)=>InvoiceTransaction::create(['invoice_id'=>$bill->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'processing']),$required],
    'orders-off'=>[true,fn()=>$orders(false),$required],
    'complimentary'=>[false,fn($d)=>$table('domains_domains',$d->id,['price_mode'=>'complimentary']),[30=>'complimentary']+$required],
    'paid-queued'=>[true,fn($d,$bill,$op)=>$op->update(['state'=>'queued']),$paid],
    'paid-suspended'=>[true,function($d,$bill,$op)use($table):void {$op->update(['state'=>'queued']);$table('services',$d->service_id,['status'=>'suspended']);},$paid],
    'paid-orders-off'=>[true,function($d,$bill)use($table,$orders):void {$table('invoices',$bill->id,['status'=>'paid']);$orders(false);},$paid],
    'unconfirmed'=>[true,fn($d,$bill,$op)=>$op->update(['state'=>'uncertain']),$paid],
    'left'=>[true,fn($d)=>$d->update(['observation'=>[...$d->observation,'renewal_ownership'=>['identity'=>ObservationRecords::identity($d),'owned'=>false,'at'=>$clock->now()->format(DATE_ATOM)]]]),$none],
];
$kind=static fn(string $template,array $data):string=>match(true){$template==='domains_domain_expired'=>'expired',
    $data['plain']??false=>'plain',$data['complimentary']=>'complimentary',default=>'other'};
// Each named state gets its own domain; every listed day sends its notice once, naming no invoice or price.
$requiredNotices=static function(array $names)use($states,$make,$kind,$clock,$reminders,$orders,$price,$retail):void {
    same(count($names),count(array_intersect_key($states,array_flip($names))),'Every named state is listed');
    foreach(array_intersect_key($states,array_flip($names)) as $state=>[$billed,$reach,$expected]){
        [$d,$bill,$op]=$make(placeholderComFixtureName('required-'.$state.'-placeholder.com'),$billed);
        $reach($d,$bill,$op);
        foreach($expected as $days=>$notice){
            $clock->instant=new DateTimeImmutable('2027-10-18T12:00:00Z -'.$days.' days');
            $before=Mail::queued(DomainNotice::class)->count();
            same($notice!==null,$reminders->remind($d->id),$state.' at '.$days.' days');
            same(false,$reminders->remind($d->id),$state.' sends once at '.$days.' days');
            $mails=Mail::queued(DomainNotice::class)->slice($before)->values();
            same($notice===null?[]:[$notice],$mails->map(fn($m)=>$kind($m->emailTemplate->key,$m->data))->all(),$state.' notice at '.$days.' days');
            foreach($mails as $mail){same([null,null,null,null],[$mail->data['invoice'],$mail->data['amount'],$mail->data['invoice_url'],$mail->data['invoice_on']],$state.' names no invoice or price');$mail->render();}
        }
        $orders(true);$price($retail);
    }
};
