<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal, EnomTestRenewal};
use Paymenter\Extensions\Servers\Domains\Services\{AccountReadBudget, DomainBilling, DomainObservation, DomainStateInputs, DomainStates};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
// An active row past expiry. The paid late renewal's registrar read says the domain is in redemption.
[$old,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-redemption-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-10-18T12:00:01Z');
$cycles->expireUnpaid($d->id);
app()->instance(Clock::class,$clock);
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.renewal'=>true]);
$product->server->settings()->create(['key'=>EnomTestRenewal::KEY,'type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$b->fingerprint,...EnomTestRenewal::protocol($b)])]);
$product->server->settings()->create(['key'=>EnomLateRenewal::KEY,'type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$b->fingerprint,'contract'=>EnomLateRenewal::CONTRACT])]);
Cache::flush();$invoice=(new DomainBilling($renewBindings,$guard,$clock,catalogue: $GLOBALS['caps']??null))->invoice($d->id,$user,1);
$op=Operation::where('invoice_id',$invoice->id)->sole();
\App\Helpers\ExtensionHelper::addPayment($invoice,null,$op->amount);Cache::flush();[$engine,$writer]=$compose($b);
$writes=$state->writes;$state->expired='RGP';
same('held',$engine->run($op->id,$writer)->state,'A redemption read holds the late renewal');
same(['renewal_restore_refused',$writes,'active'],[$op->fresh()->safe_code,$state->writes,$d->fresh()->status],'Nothing is sent and the domain stays active for later reads');
// The pages read days after expiry. The projection is the one the customer's Domains list and domain page share.
$clock->instant=new DateTimeImmutable('2027-10-25T12:00:00Z');
$customer=static function()use($d,$clock):array{$f=$d->fresh();$s=DomainStates::project($f,DomainStateInputs::load([$f->id=>$f],[$f->service_id=>$f->service]),$clock->now())->status;return [$s[0],DomainStatus::for(...$s)['reason']];};
same(['redemption',DomainStatus::RESTORE],$customer(),'The customer sees the restore step, not late renewal');
$staff=DomainDecisions::status($d->fresh());
same(['redemption','Check at the registrar whether it can still be restored, and the restore fee.'],[$staff['key'],$staff['step']],'Staff see the restore step');
// Support restores it at the registrar: the next domain read shows a later expiry.
$observation->name=$d->domain;$observation->expiryYears=2;
(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock)))->run($d->id);
same(['expired',DomainStatus::LATE],$customer(),'A restored domain returns to its normal state');
same('expired',DomainDecisions::status($d->fresh())['key'],'Staff see its normal state too');
echo "Redemption read shows the restore step until a restore\n";$nativeSuccessful=true;
