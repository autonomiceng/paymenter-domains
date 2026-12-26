<?php
// Complimentary renewal is never offered while a renewal of the domain is open, unconfirmed or already renewed this expiry.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-operation-fixture.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\ComplimentaryRenewal;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
[$first]=$acquireRenewalHolding(placeholderComFixtureName('staff-complimentary-cost-placeholder.com'));$free=$first->domain()->firstOrFail();
[$op,$d,$b]=$makeRenewal(placeholderComFixtureName('staff-complimentary-guard-placeholder.com'));
// Every grant the action needs, cost reading included, so each hidden check is the renewal guard and not a missing grant.
$staff=staffUser([...$all,Staff::COSTS]);Auth::setUser($staff);
$page=fn()=>Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id]);
$expiry=$d->fresh()->provider_expires_at->format('Y-m-d');
$set=fn(array $row)=>DB::table('domains_operations')->where('id',$op->id)->update($row);
// A paid renewal waiting to send (request #270).
$set(['state'=>'queued','base_expires_at'=>$expiry]);
expect(ComplimentaryRenewal::renewalUnsettled($d->fresh()),'An open paid renewal blocks a free one');
$page()->assertActionHidden('complimentary_renewal');
// An earlier renewal whose outcome is unknown (request #65).
$set(['state'=>'uncertain']);
expect(ComplimentaryRenewal::renewalUnsettled($d->fresh()),'An unconfirmed renewal blocks a free one');
$page()->assertActionHidden('complimentary_renewal');
// Done, but the saved expiry has not moved yet: the same expiry would be renewed twice.
$set(['state'=>'succeeded']);
expect(ComplimentaryRenewal::renewalUnsettled($d->fresh()),'A renewal of the current expiry blocks a free one');$page()->assertActionHidden('complimentary_renewal');
// Done and the expiry moved on: the next cycle is free to renew.
DB::table('domains_domains')->where('id',$d->id)->update(['provider_expires_at'=>(new DateTimeImmutable($expiry))->modify('+1 year')->format('Y-m-d')]);
expect(!ComplimentaryRenewal::renewalUnsettled($d->fresh()),'A renewal of an earlier expiry does not block');$page()->assertActionVisible('complimentary_renewal');
$set(['state'=>'rejected','base_expires_at'=>$expiry]);expect(!ComplimentaryRenewal::renewalUnsettled($d->fresh()),'A rejected renewal does not block');$page()->assertActionVisible('complimentary_renewal');
// A renewal read that fails offers no terms instead of failing the page.
$terms=new ReflectionMethod(ComplimentaryRenewal::class,'complimentaryTerms');
expect($terms->invoke(null,$d->fresh())!==[],'A settled domain is offered priced terms');
$broken=new class extends \Paymenter\Extensions\Servers\Domains\Models\Domain { public function operations(){throw new RuntimeException('Synthetic renewal read failure');} };
$fresh=$d->fresh();$broken->setRawAttributes($fresh->getAttributes(),true);$broken->exists=true;$broken->setRelation('service',$fresh->service);
same([],$terms->invoke(null,$broken),'A failed renewal read offers no complimentary terms');
// Staff approve the cost the dialog showed. When it changes while the dialog is open, nothing is renewed until they open it again.
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');$renewals=fn()=>$free->operations()->where('action','renew')->get()->map(fn($op)=>$op->policy['renewal']['cost_cap']['amount'])->all();
$open=fn()=>Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$free->id])->mountAction('complimentary_renewal');$dialog=$open();$clock->instant=$clock->now()->modify('+1 minute');$observeRenewalCost($b,'8.5000');
$dialog->callMountedAction();same([],$renewals(),'A cost staff did not see is not approved');
$open()->callMountedAction();same(['8.5000'],$renewals(),'The cost they saw is the one approved');
echo "Complimentary renewal guard passed.\n";
$nativeSuccessful=true;
