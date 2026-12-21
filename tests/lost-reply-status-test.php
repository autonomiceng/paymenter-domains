<?php
// Native Check status must explain its local history stop. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/registration-fixture.php';
require __DIR__.'/Support/staff-panel.php';staffPanel();
$binding=$bindingFor(0);
$makeEngine($binding,static function():never{throw new RuntimeException('PRIVATE-REPLY');});
$op=$new(placeholderComFixtureName('status-lost-placeholder.com'));$result=$runRegistration($op);
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.invoices.update']);Illuminate\Support\Facades\Auth::setUser($staff);
$service=new Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation($claims,$freshBindings,$clock);
$result=$service->run($result->id)->fresh();
same('awaiting_answer',$result->policy['status_check']['outcome'],'A local rule is not a failed registrar read');
config(['domains.time_zone'=>'America/Los_Angeles']);
$deadline=(new DateTimeImmutable(($result->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']))->modify('+24 hours');
same($deadline->getTimestamp(),$result->policy['status_check']['answer_after'],'Staff can record an answer after 24 hours');
$at=Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($deadline);
$words=\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::for($result);
expect(str_contains($words['body'],$at),'Staff gets a real Pacific time');
$page=Livewire\Livewire::test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$result->id]);
$page->assertSee($at)->assertActionHidden('enom_answer')->assertDontSee('PRIVATE-REPLY');
$customerAt=(new DateTimeImmutable(($result->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']))->modify('+24 hours')->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('j'); // The deadline day, whatever the date format.
$hasDeadline=static fn(string $text)=>(bool)preg_match('/(?<!\d)'.$customerAt.'(?!\d)/',$text);
require __DIR__.'/Support/owner-pages.php';
$customer=App\Models\User::findOrFail($result->domain->user_id);
Illuminate\Support\Facades\Auth::setUser($customer);
$request=Illuminate\Http\Request::create('/domains/'.$result->domain_id,'GET');
$request->setUserResolver(fn()=>$customer);$request->setLaravelSession(app('request')->session());
$html=(new Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($request,$result->domain_id)->render();
$notice=storefrontDom($html)->query('//*[@role="status" and contains(@class,"domains-notice")]')->item(0);
expect($notice!==null,'Customer sees the uncertain registration notice');
expect(!str_contains($html,'Ask Enom')&&!str_contains($html,'You can record'),'Customer view has no staff registrar instruction');
expect($hasDeadline($notice->textContent),'Customer sees the real PT deadline');
// The optional support link may stay; before the deadline the check itself asks nothing of the customer.
$said=Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::notice($owners->present($result->domain->fresh()),'https://support.example.test');
expect($said['tone']==='prog'&&!(\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::forCustomer($result->fresh())['asks']??false),'Waiting for our registrar check asks no customer action');
// A renewal waiting on the registrar's answer is called a renewal, not a registration (renewal-uncertain R1).
require_once __DIR__.'/Support/renewal-attempts.php';
// Restore the original row afterwards.
$original=['action'=>$result->action];
$sentAt=new DateTimeImmutable(($result->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']);
$row=Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$result->id);
$row->update(['action'=>'renew']);
try{$said=withSealedRenewal($result->refresh(),static fn($renewal)=>\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::forCustomer($renewal),at:$sentAt);}
finally{$row->update($original);$result->refresh();}
expect(str_contains($said['body'],'renewal')&&!str_contains($said['title'].$said['body'],'registration')&&$hasDeadline($said['body']),'A waiting renewal says renewal, with the same deadline');
same('uncertain',$result->state,'No fabricated completion');same(null,($result->acquisitionAttempt()?->attempt() ?? [])['execution'],'Attempt remains unchanged');
// Once the usual wait is over, the customer notice still asks for nothing urgent; its words are checked on the page.
$waitClock=app(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class);$waitClock->instant=(new DateTimeImmutable(($result->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']))->modify('+25 hours');
$late=\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::forCustomer($result);
same('prog',$late['tone'],'A passed wait still asks the customer for nothing urgent');
$nativeSuccessful=true;echo "Native local status stop explains next step and real PT time.\n";
