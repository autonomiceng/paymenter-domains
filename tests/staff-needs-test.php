<?php
// What needs staff now at a registrar: one row per account while it lasts, none after. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-tlds.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, Reads};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\StaffNeeds;
staffData(); tldPanel();
Operation::query()->update(['state'=>'succeeded']);
$account=Account::where('server_id',2)->sole(); $domain=Domain::where('server_id',2)->sole();
$requests=static fn(bool $on)=>Account::withVerifiedBindingWrite(static fn()=>$account->fresh()->update(['processing_enabled'=>$on]));
$order=static fn(string $state,?string $code=null,string $basis='paid_invoice')=>Operation::create(operationRow([
    'server_id'=>2,'registrar_key'=>'enom','account_fingerprint'=>$account->account_fingerprint,'domain_id'=>$domain->id,'service_id'=>$domain->service_id,
    'authority_generation'=>1,'operation_key'=>'needs-'.Operation::count(),'action'=>'renew','state'=>$state,'safe_code'=>$code,'funding_basis'=>$basis,
    'payload'=>[],'policy'=>[],...MoneyFacts::blank()]));
$budget=static fn(array $values)=>DB::table('domains_read_budgets')->updateOrInsert(['server_id'=>2],
    ['account_fingerprint'=>$account->account_fingerprint,'window_at'=>0,'leases'=>'[]',...$values]);
$now=app(Clock::class)->now()->getTimestamp();
$needs=static function(): array { nextRequest(); return array_map(static fn($r)=>[$r['key'],$r['count'],$r['since']],Reads::needsStaff()); };

same([],$needs(),'An account with nothing waiting needs nobody, also while its requests are off');
$requests(true);
$waits=$order('queued'); $order('held','renewal_state_unconfirmed'); $order('waiting'); $order('queued',null,'complimentary');
same([],$needs(),'A paid request on its way needs nobody, and a held one has its own review');

$requests(false);
same([['requests_off:2',1,null]],$needs(),'Paid work waits while requests are off. Unpaid, free and reviewed requests don’t count');
$invoice=App\Models\Invoice::withoutEvents(static fn()=>App\Models\Invoice::create(['user_id'=>App\Models\User::value('id'),'currency_code'=>'USD','status'=>'pending','due_at'=>now()]));
$renewal=$order('waiting'); $renewal->update(['invoice_id'=>$invoice->id]); $unpaid=$needs();
DB::table('invoices')->where('id',$invoice->id)->update(['status'=>'paid']);
same([[['requests_off:2',1,null]],[['requests_off:2',2,null]]],[$unpaid,$needs()],'A renewal counts from its payment, before a worker takes it');
$renewal->update(['state'=>'succeeded']);
// A worker that meets the closed switch holds an order it had already started. It still waits for the account.
$waits->update(['state'=>'held','safe_code'=>'processing']);
same([['requests_off:2',1,null]],$needs(),'The row stays when the worker holds the order because requests are off');
$waits->update(['state'=>'queued','safe_code'=>null]);
$requests(true);
$order('held','registrar_balance_insufficient'); $order('queued','registrar_balance_insufficient_or_unknown');
same([['registrar_funds:2',2,null]],$needs(),'An order and a renewal wait for money at the registrar');

$budget(['down_since'=>$now-3500,'down_until'=>$now+60]);
same([['registrar_funds:2',2,null]],$needs(),'A short outage ends without staff');
$budget(['down_since'=>$now-3700,'down_until'=>$now+60]);
same([['registrar_silent:2',3,$now-3700]],$needs(),'After an hour without an answer every paid request waits for the registrar');
$budget(['login_refused'=>LoginRefused::KEY,'login_refused_at'=>$now-30]);
same([['login_refused:2',3,$now-30]],$needs(),'A refused login comes first: nothing goes out until it is fixed');
$budget(['login_refused'=>null,'down_since'=>null,'down_until'=>0]);

$waits->update(['state'=>'pending']); Operation::whereIn('safe_code',['registrar_balance_insufficient','registrar_balance_insufficient_or_unknown'])->update(['state'=>'succeeded']);
same([],$needs(),'Nothing is left once the requests went out');
$episode=DB::transaction(static fn()=>Audit::append((int)$account->id,'notice_open',['at'=>now()],bin2hex(random_bytes(32)),'account'));
same([['low_balance:2',0,null]],$needs(),'A balance below the coming renewals shows before anything waits');
Audit::closeNotice((int)$episode,'balance_recovered',$now);
same([],$needs(),'A top-up that covers them ends it');

$order('queued'); $requests(false); nextRequest(); $row=Reads::needsStaff()[0]; $queries=0;
same(['requests_off','Enom','Synthetic registrar'],[$row['code'],$row['registrar'],$row['account']],'The row names the account and its registrar');
expect(str_contains($row['url'],'account=2')||str_ends_with($row['url'],'/2'),'It opens the account');
DB::listen(static function() use(&$queries): void { $queries++; });
Reads::needsStaff(); $few=$queries; for($i=0;$i<20;$i++){$order('queued');} $queries=0; Reads::needsStaff();
same($few,$queries,'staff.needs: More waiting requests cost no more reads');
// Additional accounts with an open balance notice each still take one account read.
$other = fixtureAccount(3, 'enom', 'synthetic-second-enom');
$otherAccount = Account::where('server_id', $other['server_id'])->sole();
$open = static fn (Account $a) => DB::transaction(static fn () =>
    Audit::append((int) $a->id, 'notice_open', ['at'=>now()], bin2hex(random_bytes(32)), 'account'));
$notice = $open($otherAccount);
Audit::closeNotice((int) $notice, 'notice_accepted', $now);
$waitingAccount = Account::where('server_id', 1)->sole();
$open($waitingAccount);
$queries = 0;
$rows = StaffNeeds::requests();
same([['low_balance:1',0],['requests_off:2',21],['low_balance:3',0]], array_map(static fn ($r) => [$r['key'], $r['count']], $rows),
    'The dashboard reads accepted and open notices across distinct accounts and keeps row precedence');
same(2, $queries, 'One read of every account with its latest notice and status, and one grouped request count');
$nativeSuccessful=true;echo "What needs staff at a registrar appears and ends with its cause.\n";
