<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Money\Allocations;

use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\DisputeRecoveries;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};

/** Bind signed payments to returns and calculate the remaining shares without reading or writing storage. */
final class InvoiceBalance
{
    /** The native key of a Domains account credit movement, in plain text: operation, cause ('refund', 'late:N', 'void:...'
     * or 'recovery:...'), the Credit row and each payment's share. The money record reads every movement back from it. */
    public static function creditKey(int $op,string $increment,int $credit,array $split): string
    {
        ksort($split,SORT_NUMERIC);
        $key='domains-credit:'.$op.':'.$increment.':'.$credit.':'.implode(',',array_map(fn($id,$minor)=>$id.'.'.$minor,array_keys($split),$split));
        if(strlen($key)>255){throw new OperationRefused(OperationFailure::PaymentReview,'Too many payments for one credit. Check the invoice payments.');}
        return $key;
    }
    /** [operation, cause, Credit id, payment id => minor] of a key creditKey() wrote; null for any other text. */
    public static function creditParts(string $key): ?array
    {
        if(!preg_match('/^domains-credit:(\d+):(refund|late:\d+|void:[0-9a-f]{64}|recovery:[0-9a-f]{64}):(\d+):(\d+\.\d+(?:,\d+\.\d+)*)$/D',$key,$m)){return null;}
        $split=[];foreach(explode(',',$m[4]) as $share){[$id,$minor]=explode('.',$share);$split[(int)$id]=(int)$minor;}
        return min([(int)$m[1],(int)$m[3],...$split])>0&&self::creditKey((int)$m[1],$m[2],(int)$m[3],$split)===$key?[(int)$m[1],$m[2],(int)$m[3],$split]:null;
    }

    public static function debt(int $T,bool $cancelled): array
    { return ['T'=>$T,'invalidDebt'=>$T<0||($cancelled&&$T!==0)]; }

    /** First ledger row matching the receipt identity and the caller's chosen allocation key. */
    public static function ledgerAllocation(array $money, array $receipt, mixed $key): ?array
    {
        return collect($money['ledger'])->first(fn ($entry) => $entry['gateway_id'] === $receipt['gateway_id']
            && $entry['payment_intent_id'] === $receipt['receipt'] && $entry['allocation_key'] === $key);
    }

    public static function unbound(): \DomainException
    { return new OperationRefused(OperationFailure::PaymentReview,'Payment records do not match their original transactions. Reconcile the invoice with the payment gateway before retrying.'); }

    /** Native signed rows, retained local plans and the payment owner's verified posting facts. No queries or I/O. */
    public static function record(iterable $rows, iterable $peers, array $ledger, bool $ownerHold = false,int $T=0,bool $cancelled=false,array $facts=[],bool $gatewayHold=false,array $decisions=[],array $externalRecovery=[],array $lines=[]): array
    {
        $rows = [...$rows]; $peers = [...$peers];
        $receipts = []; $negative = []; $pending = false; $used = []; $U = 0; $N = 0; $local = $externalRecovery;
        foreach ($rows as $row) {
            if ($row['status'] === 'processing') { $pending = true; }
            if ($row['status'] !== 'succeeded') { continue; }
            $minor = PricingRule::minor($row['amount']);
            $refunded = PricingRule::minor($row['refunded_amount'] ?? '0.00');
            if ($refunded<0 || $refunded>max(0,$minor)) { throw new OperationRefused(OperationFailure::PaymentReview,'Invalid refund amount. Review the original payment before retrying.'); }
            $N += $minor - $refunded;
            if (str_starts_with($row['transaction_id'] ?? '', 'domains-credit:')) {
                if (!($row['creditTransfer']??false) || isset($local[$row['transaction_id']]) || $refunded!==0 || $row['gateway_id']!==0) { throw new OperationRefused(OperationFailure::PaymentReview,'Duplicate or refunded credit transfer. Review the invoice payment history.'); }
                $local[$row['transaction_id']] = ['minor'=>$minor,'at'=>$row['at']??null]; continue;
            }
            if ($minor <= 0) { if ($minor < 0 || $row['cardOk']) { $negative[$row['id']] = $row; } continue; }
            $fact=$facts[$row['id']]??null;
            if ($row['cardOk'] && (!$fact || $fact['gross']!==$minor || $fact['intent']!==$row['transaction_id']
                || $fact['refunded']!==$refunded || $fact['invalid'])) { throw self::unbound(); }
            if (!$row['cardOk'] && $fact) { throw self::unbound(); }
            $receipts[$row['id']] = ['gross'=>$minor, 'knownCard'=>(bool)$row['cardOk'],
                'refundable_minor'=>$fact['refundable_minor']??null, 'refund_refusal'=>$fact['refund_refusal']??null, 'completed'=>0, 'reserved'=>0, 'credit'=>0, 'external'=>0,
                'recovered'=>0, 'billPaid'=>0, 'hold'=>$fact['hold']??false, 'review'=>false, 'cashRefunded'=>$refunded, 'gatewayCredit'=>$fact['credit']??0, 'disputeLosses'=>$fact['dispute_losses']??[], 'cardOk'=>(bool)($row['cardOk'] ?? false), 'gateway_id'=>$row['gateway_id'], 'receipt'=>$row['transaction_id']];
        }
        ksort($receipts, SORT_NUMERIC);
        $identity = static fn($gateway, $receipt, $key): string => json_encode([$gateway, $receipt, $key], JSON_THROW_ON_ERROR);
        $entries = [];
        foreach ($ledger as $entry) {
            if (!isset($entry['gateway_id'], $entry['payment_intent_id'], $entry['allocation_key'], $entry['state'], $entry['amount_minor'])
                || !ctype_digit((string)$entry['amount_minor'])) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return record is invalid. Reconcile the invoice with the gateway.'); }
            $observation = str_starts_with($entry['allocation_key'], 'stripe:');
            $states = $observation ? ['open','inquiry','warning','won','lost','cleared','refunded','failed'] : ['reserved','pending','review','refunded','credited','void'];
            if (!in_array($entry['state'], $states, true) || $observation && !preg_match('/^stripe:(refund|dispute):.+$/D', $entry['allocation_key'])) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return status is invalid. Reconcile the invoice with the gateway.'); }
            if ($entry['state'] === 'void' && ($entry['allocation_key'] === 'excess' || isset($entry['sent_at']) || isset($entry['refund_id']) || !empty($entry['recheck']))) { throw new OperationRefused(OperationFailure::PaymentReview,'Cancelled payment return is inconsistent. Review the original payment before retrying.'); }
            $key = $identity($entry['gateway_id'], $entry['payment_intent_id'], $entry['allocation_key']);
            if (isset($entries[$key]) && $entries[$key] !== $entry) { throw new OperationRefused(OperationFailure::PaymentReview,'Payment return records conflict. Reconcile the original payment before retrying.'); }
            $entries[$key] = $entry;
        }
        [$returns,$released,$assessments,$staffRefunds,$recoveredElsewhere]=self::owned($local,$receipts,$entries,$peers,$decisions,$externalRecovery);
        // AE validates its own postings and exposure. Bind those facts to the exact native payment,
        // consuming each signed movement once; workflow rows only establish local entitlement and completion.
        foreach ($facts as $id=>$fact) {
            if (!isset($receipts[$id]) || !$receipts[$id]['knownCard']) { throw self::unbound(); }
            $r=&$receipts[$id];
            foreach ($fact['movements'] as $key=>[$minor,$credit]) {
                $matches=array_filter($negative,fn($row)=>$row['transaction_id']===$key && $row['cardOk']);
                if (count($matches)>1) { throw self::unbound(); }
                foreach ($matches as $nativeId=>$row) {
                    if (isset($used[$nativeId]) || PricingRule::minor($row['amount'])!==$minor || (bool)$row['creditTransfer']!==$credit) { throw self::unbound(); }
                    $used[$nativeId]=true;
                }
            }
            $r['reserved']=$fact['reservation'];
            $r['external']=$fact['refunded']+$fact['loss'];
            $r['completed']=$fact['credit'];
            unset($r);
        }
        $cashShares=[];
        foreach($facts as $id=>$fact){
            $remaining=$fact['refunded'];$confirmed=$fact['confirmed_refunds'];ksort($confirmed,SORT_STRING);
            foreach($confirmed as $key=>$minor){$cashShares[$id][$key]=min($remaining,$minor);$remaining-=$cashShares[$id][$key];}
            $receipts[$id]['confirmedRefunds']=$cashShares[$id]??[];
        }
        foreach ($entries as $key=>&$entry) {
            $ids=array_keys(array_filter($receipts,fn($r)=>$r['gateway_id']===$entry['gateway_id'] && $r['receipt']===$entry['payment_intent_id']));
            if (count($ids)!==1 || !isset($facts[$id=$ids[0]])) { throw self::unbound(); }
            $r=&$receipts[$id];
            $state=$entry['state'];$entry['completed_minor']=0;
            $r['billPaid']+=$entry['bill_paid_minor']??0;
            if ($state==='refunded' && !str_starts_with($entry['allocation_key'],'stripe:')) {
                $refund='refund:'.($entry['refund_id']??'');
                if(($facts[$id]['confirmed_refunds'][$refund]??null)!==(int)$entry['amount_minor']||!isset($cashShares[$id][$refund])){throw self::unbound();}
                $cash=$entry['completed_minor']=$cashShares[$id][$refund];unset($cashShares[$id][$refund]);
                $r['completed']+=$cash;$r['external']-=$cash;
            } elseif ($state==='credited') {
                $credit=$facts[$id]['credit_allocations'][$entry['allocation_key']]??null;
                if(!$credit||$credit['amount_minor']!==(int)$entry['amount_minor']||$credit['credit_id']!==(int)($entry['credit_id']??0)||$credit['key']!==$entry['return_key']){throw self::unbound();}
                $entry['completed_minor']=$credit['amount_minor'];
            }
            // When the owner's return actually moved: Stripe's refund time, or its fallback credit's native row.
            $entry['completed_at']=match($state){'refunded'=>(int)($entry['provider_created_at']??$entry['updated_at']??0)?:null,
                'credited'=>collect($negative)->firstWhere('transaction_id',$entry['return_key']??null)['at']??null,default=>null};
            if (str_starts_with($entry['allocation_key'],'stripe:') && !($state==='refunded' && array_filter($entries,fn($other)=>!str_starts_with($other['allocation_key'],'stripe:') && $other['payment_intent_id']===$entry['payment_intent_id'] && $other['state']==='refunded' && ($other['refund_id']??null)===($entry['refund_id']??null)))) { $r['cardOk']=false; }
            $r['review']=$r['review']||$state==='review'||!empty($entry['recheck'])||str_starts_with($entry['allocation_key'],'stripe:dispute:')&&in_array($state,['open','inquiry','warning'],true);
            unset($r);
        }
        unset($entry);
        foreach ($receipts as $id=>&$r) {
            $r['net']=$r['gross']-($facts[$id]['actual']??$r['cashRefunded'])-$r['reserved']-$r['credit']+$r['recovered'];
            // A paid dispute bill covers only what this payment overpaid. It never adds money to return.
            $covered=min($r['billPaid'],max(0,-$r['net']));
            $r['net']+=$covered;$r['recovered']+=$covered;$recoveredElsewhere+=$covered;
        }
        unset($r);
        $F = 0;
        foreach ($negative as $id=>$row) {
            if (isset($used[$id])) { continue; }
            if ($row['cardOk'] || str_starts_with($row['transaction_id']??'','ae-loss-') || str_starts_with($row['transaction_id']??'','ae-return-')) { throw self::unbound(); }
            $F -= PricingRule::minor($row['amount']);
        }
        $deficit = $F; $positive = 0; $reserved = 0; $hold = $gatewayHold;
        foreach ($receipts as &$r) {
            $deficit += max(0, -$r['net']); $positive += max(0, $r['net']); $reserved += $r['reserved']; $hold = $hold || $r['hold'];
        }
        unset($r);
        $pool = $N + $recoveredElsewhere - $reserved;
        if ($pool !== $positive - $deficit) { throw new OperationRefused(OperationFailure::PaymentReview,'Invoice balance and payment shares differ. Reconcile the invoice payments before retrying.'); } $overdrawn = $pool < 0;
        $debt=self::debt($T,$cancelled);
        $held = ($overdrawn || $hold || $ownerHold || $debt['invalidDebt']) ? 0 : $pool;
        $lines['staffByLine'] = self::staffByLine($staffRefunds);
        $returnable=$debt['invalidDebt']?0:($cancelled?$held:self::returnable($debt+$lines+['held'=>$held]));
        $settled = $T===0 && !$debt['invalidDebt'] && $pool === 0 && $reserved === 0 && !$pending && !$hold && !$overdrawn;
        $fingerprint = hash('sha256', json_encode([$rows, $peers, $decisions, $entries, $facts, $T, $ownerHold], JSON_THROW_ON_ERROR));
        return $debt+$lines+['ledger'=>array_values($entries)]+compact('hold','receipts', 'N', 'U', 'F', 'pending', 'ownerHold', 'deficit', 'pool', 'recoveredElsewhere', 'overdrawn', 'held', 'returnable', 'settled', 'fingerprint', 'returns', 'released', 'assessments', 'staffRefunds');
    }

    /** Each line keeps the basis of its first non-void staff refund. */
    private static function staffByLine(array $staffRefunds): array
    {
        $lines = [];
        foreach ($staffRefunds as $decision) {
            if ($decision['void']) { continue; }
            foreach ($decision['lines'] as $id => $minor) {
                $lines[$id] ??= ['basis'=>$decision['bases'][$id], 'returned'=>0];
                $lines[$id]['returned'] += $minor;
            }
        }
        return $lines;
    }

    public static function refundLine(array $record, int $id, int $prior = 0): array
    {
        $share = $record['lineShares'][$id] ?? 0;
        $staff = $record['staffByLine'][$id] ?? null;
        $basis = $staff['basis'] ?? $share;
        $returned = $prior + ($staff['returned'] ?? 0);
        // A later credit note can reduce the current share, but cannot consume the same refund twice.
        return ['share_minor'=>$share, 'basis_minor'=>$basis, 'returned_minor'=>$returned,
            'remaining_minor'=>max(0, min($share, $basis - $returned))];
    }

    /** Fund the remaining shares of other lines and any live debt beyond their original refund bases. */
    public static function returnable(array $record, ?int $closingLine = null): int
    {
        $debt = $record['T'] - ($record['lineShares'][$closingLine] ?? 0);
        $open = 0;
        foreach ($record['lineShares'] ?? [] as $id => $share) {
            if ($id === $closingLine) { continue; }
            $open += isset($record['staffByLine'][$id]) ? self::refundLine($record, $id)['remaining_minor'] : $share;
        }
        return $record['invalidDebt'] ? 0 : max(0, $record['held'] - max($debt, $open));
    }

    /**
     * Each operation's returns, read from what moved: Domains credit rows (their keys name the operation, cause, Credit and
     * shares), AE allocations keyed to the operation, and the gateway's closed-invoice return of a receipt, which belongs only
     * to the request whose adoption record names it. Released void allocations and dispute assessments come from their decision rows.
     * Anything that does not tie back to an operation, a payment or a decision needs review. Adds Domains credit and
     * recovered credit to each receipt.
     * @return array{0:array<int,list<array>>,1:array<int,array<string,array{minor:int,credit_id:?int,at:mixed}>>,2:list<array>,3:array<string,array>,4:int} returns per operation (refund first,
     *   then late returns, then the closed-invoice return; 'at' is its Domains credit row's time), released {minor, credit_id,
     *   at: its decision's time} per operation and allocation key, dispute assessments, staff decisions keyed by allocation, net credit applied to other bills
     */
    private static function owned(array $local, array &$receipts, array $entries, array $peers, array $decisions, array $externalRecovery): array
    {
        $disagree=static fn()=>new OperationRefused(OperationFailure::PaymentReview,'Payment return records do not agree. Review the invoice and credit history.');
        $to=array_column($peers,'return_to','id');ksort($to);$groups=$moved=$released=$assessments=$staffRefunds=[];
        $recoveredElsewhere=0;
        foreach($local as $key=>['minor'=>$minor,'at'=>$at]){
            [$op,$increment,$credit,$split]=self::creditParts($key)??throw $disagree();
            $recovery=str_starts_with($increment,'recovery:');
            if(!array_key_exists($op,$to)||array_diff_key($split,$receipts)||array_sum($split)!==abs($minor)||($minor>0)!==$recovery){
                throw new OperationRefused(OperationFailure::PaymentReview,'Account credit doesn’t match the refund. Check the invoice payments and credit history.');
            }
            if(!$recovery){foreach($split as $id=>$share){$receipts[$id]['credit']+=$share;}}
            $moved[$op][$increment]=['credit'=>$credit,'split'=>$split,'at'=>$at,'key'=>$key];
        }
        $adopted=[];
        foreach($decisions as $d){
            if($d['kind']!==OperationWriter::CLOSED_ADOPTION){continue;}
            if(!preg_match('/^domains:closed:(\d+):receipt:([0-9a-f]{64})$/D',(string)($d['allocation']??''),$a)||(int)$a[1]!==$d['operation_id']||isset($adopted[$a[2]])){throw $disagree();}
            $adopted[$a[2]]=$a[0];
        }
        foreach($entries as $entry){
            $key=$entry['allocation_key'];$receipt=hash('sha256',(string)$entry['payment_intent_id']);
            if($excess=$key==='excess'){$key=$adopted[$receipt]??null;unset($adopted[$receipt]);}
            if($key===null||!preg_match('/^domains:(operation|closed):(\d+):(?:(refund|late:\d+):)?receipt:([0-9a-f]{64})$/D',$key,$m)){continue;}
            $ids=array_keys(array_filter($receipts,fn($r)=>$r['gateway_id']===$entry['gateway_id']&&$r['receipt']===$entry['payment_intent_id']));
            $op=(int)$m[2];$increment=$m[1]==='closed'?'closed':$m[3];
            if(count($ids)!==1||!array_key_exists($op,$to)||($m[1]==='closed')!==($m[3]==='')||!hash_equals($m[4],$receipt)){throw self::unbound();}
            if(isset($groups[$op][$increment]['allocations'][$key])){throw new OperationRefused(OperationFailure::PaymentReview,'A payment return is recorded twice. Review the retained payment records.');}
            $groups[$op][$increment]['allocations'][$key]=['transaction_id'=>$ids[0],'gateway_id'=>$entry['gateway_id'],'receipt'=>$entry['payment_intent_id'],'key'=>$key,
                'amount_minor'=>(int)$entry['amount_minor'],'state'=>$entry['state']]+($excess?['gateway_key'=>'excess']:[]);
        }
        if($adopted){throw $disagree();}
        foreach($decisions as $d){
            $op=$d['operation_id'];
            if($d['kind']===OperationWriter::CLOSED_ADOPTION){continue;}
            if($d['kind']===OperationWriter::STAFF_REFUND){
                $key=$d['key'];$receipt=$receipts[$d['payment']]??throw $disagree();
                $entry=self::ledgerAllocation(['ledger'=>$entries],$receipt,$key);
                if(!$entry||isset($staffRefunds[$key])||!$receipt['knownCard']||!array_key_exists($op,$to)
                    ||(int)$entry['amount_minor']!==array_sum($d['lines'])){throw $disagree();}
                $staffRefunds[$key]=$d+['void'=>$entry['state']==='void'];
                continue;
            }
            if($d['kind']===OperationWriter::VOID_RELEASE){
                $a=null;foreach($groups[$op]??[] as $g){$a??=$g['allocations'][$d['allocation']??'']??null;}
                $native=$moved[$op]['void:'.hash('sha256',(string)($d['allocation']??''))]??null;unset($moved[$op]['void:'.hash('sha256',(string)($d['allocation']??''))]);
                if(!$a||$a['state']!=='void'||!is_int($d['minor']??null)||$d['minor']<0||$d['minor']>$a['amount_minor']||isset($released[$op][$a['key']])
                    ||($native===null?$d['minor']!==0:$native['split']!==[$a['transaction_id']=>$d['minor']])){
                    throw new OperationRefused(OperationFailure::PaymentReview,'Cancelled payment return changed. Reconcile the return history before retrying.');
                }
                $released[$op][$a['key']]=['minor'=>$d['minor'],'credit_id'=>$native['credit']??null,'at'=>$d['recorded_at']??null];
            }else{
                $recovery='recovery:'.DisputeRecoveries::key((string)($d['increment']??''),(string)($d['dispute']??''));$native=$moved[$op][$recovery]??null;unset($moved[$op][$recovery]);
                if(!is_int($d['payment']??null)||!isset($receipts[$d['payment']])||!is_int($d['owed']??null)||!is_int($d['lost']??null)||($native!==null&&array_keys($native['split'])!==[$d['payment']])
                    ||(isset($d['credit_key'])&&($native['key']??null)!==$d['credit_key'])){
                    throw new OperationRefused(OperationFailure::PaymentReview,'Credit recovery records do not agree. Review the invoice and credit history.');
                }
                $removed=$native['split'][$d['payment']]??0;
                // A late win restores credit used on the separate bill. Preserve the original payment as evidence.
                if($removed && isset($externalRecovery[$native['key']])){
                    $entry=self::ledgerAllocation(['ledger'=>$entries],$receipts[$d['payment']],'stripe:dispute:'.$d['dispute']);
                    if(!empty($externalRecovery[$native['key']]['restored']) && ($entry['state']??null)==='won'
                        && (int)($entry['bill_invoice_id']??0)===($d['bill_invoice_id']??null)){$removed=0;}
                    $recoveredElsewhere+=$removed;
                }
                $receipts[$d['payment']]['recovered']+=$removed;
                $assessments[]=['operation_id'=>$op,'dispute'=>$d['dispute'],'increment'=>$d['increment'],'payment'=>$d['payment'],'lost'=>$d['lost'],'owed'=>$d['owed'],'removed'=>$removed,'credit'=>$native['credit']??null,'at'=>$native['at']??null,'bill_invoice_id'=>$d['bill_invoice_id']??null];
            }
        }
        $returns=[];
        foreach($to as $op=>$destination){
            foreach($moved[$op]??[] as $increment=>$native){
                if(!preg_match('/^(refund|late:\d+)$/D',$increment)){throw $disagree();}
                $groups[$op][$increment]['native']=$native;
            }
            $order=array_keys($groups[$op]??[]);usort($order,fn($a,$b)=>[$a!=='refund',$a==='closed',(int)substr($a,5)]<=>[$b!=='refund',$b==='closed',(int)substr($b,5)]);
            if(isset($groups[$op]['refund'])!==in_array($destination,['original_payment','account_credit'],true)||(($groups[$op]??[])&&$destination===null)||!in_array($destination,[null,...Operation::RETURN_TO],true)){throw $disagree();}
            foreach($order as $increment){
                $g=$groups[$op][$increment];$allocations=array_values($g['allocations']??[]);$bridge=array_sum($g['native']['split']??[]);
                $plan=['increment'=>$increment,'to'=>$increment==='refund'?$destination:($allocations?'original_payment':'account_credit'),'credit_id'=>$g['native']['credit']??null,'bridge_minor'=>$bridge,'at'=>$g['native']['at']??null,'payments'=>[]];
                if(($plan['to']==='original_payment')!==(bool)$allocations){throw $disagree();}
                $paid=$g['native']['split']??[];foreach($allocations as $a){$paid[$a['transaction_id']]=($paid[$a['transaction_id']]??0)+$a['amount_minor'];}ksort($paid);
                foreach($paid as $id=>$minor){$plan['payments'][]=['id'=>$id,'amount_minor'=>$minor];}
                $plan['allocations']=array_map(fn($a)=>array_diff_key($a,['state'=>true]),$allocations);
                $plan['amount']=PricingRule::decimal(array_sum($paid));
                $returns[$op][]=$plan;
            }
        }
        return [$returns,$released,$assessments,$staffRefunds,$recoveredElsewhere];
    }

    /** Deterministic receipt-id order pays any invoice deficit before allowing another receipt out. */
    public static function heldFor(array $record, int $receiptId): array
    {
        $minor=self::share($record,$receiptId,$record['returnable']);
        return ($record['receipts'][$receiptId]['cardOk']??false) ? ['card'=>$minor,'credit'=>0] : ['card'=>0,'credit'=>$minor];
    }
    /** A deliberate refund can leave debt. Only the selected verified card can fund it. */
    public static function staffCardLimit(array $record,int $paymentId): int
    {
        $r=$record['receipts'][$paymentId]??null;
        if (!$r || !$r['knownCard'] || $record['pending'] || $r['refund_refusal']!==null
            || !is_int($r['refundable_minor']) || $r['refundable_minor']<=0) { return 0; }
        return min($r['refundable_minor'],self::share($record,$paymentId,$record['held']));
    }
    private static function share(array $record,int $receiptId,int $left): int
    {
        foreach ($record['receipts'] as $id=>$r) {
            $minor = min(max(0, $r['net']), $left); $left -= $minor;
            if ($id === $receiptId) { return $minor; }
        }
        return 0;
    }
}
