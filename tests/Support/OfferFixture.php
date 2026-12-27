<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ReadCommand, Transport, Environment as EnomEnvironment};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{OfferScheduler, Writer};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, HoldingObservationWork};
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Jobs\RunRuntime;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{Driver, ReadAdapter, OfferFeed};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Cost,Intent,OfferState};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,CostUnit};
use Paymenter\Extensions\Servers\Domains\Models\{Price,Tld};

/** Arrange synthetic commerce rows for current catalogue tests. */
final class OfferFixture
{
    public function batch(AccountBinding $binding): void
    {
        DB::table('domains_accounts')->where('server_id',$binding->serverId)->update(['catalogue_defaults'=>OfferState::json(new Intent(defaultSell:false))]);
        Tld::where('server_id',$binding->serverId)->where('account_fingerprint',$binding->fingerprint)->orderBy('id')->chunkById(100,static function($rows)use($binding):void {
            foreach($rows as $tld){
                $prices=Price::where('server_id',$binding->serverId)->where('account_fingerprint',$binding->fingerprint)->where('tld',$tld->tld)->get();
                $retained=$tld->catalogue_retained_annual_retail;$terms=[];$transfers=false;
                foreach($prices as $price){
                    if($price->action==='register'){$terms[]=(int)$price->term;}
                    if($price->action==='transfer'){$transfers=true;}
                    if($price->wholesale===null||$price->fresh_until===null){continue;}
                    $cost=new Cost($price->action,(int)$price->term,true,OfferState::money($price->wholesale,4),CostUnit::TermTotal,$price->source,$price->observed_at->toDateTimeImmutable(),$price->fresh_until->toDateTimeImmutable());
                    DB::table('domains_prices')->where('id',$price->id)->update([...costColumns(OfferState::json(OfferState::encodeCost($cost)))]);
                }
                $intent=new Intent(defaultSell:false,sell:$terms!==[],longest:$terms?max($terms):null,transfers:$transfers,
                    stops:OfferState::decode($tld->catalogue_intent)['stops']??[]);
                DB::table('domains_tlds')->where('id',$tld->id)->update(['catalogue_intent'=>OfferState::json($intent),
                    'catalogue_facts'=>null,'catalogue_revision'=>1,'catalogue_retained_annual_retail'=>$retained]);
            }
        });
    }
    // Count scheduled minutes to the last saved result. Both queues run together at 10x.
    //                   today, 10x, allowed turns, physical reads per name or price list
    public const BUDGETS = [
        'holdings'   => [19, null, [3], 5],
        'sold facts' => [19, null, [1], 2],
        'both'       => [19, 190, [4,35], 7],
        'first list' => [587, 5870, [1,1], 5],
        'Sync after repair' => [587, 5870, [1,1], 5],
    ];

    public static function endings(int $count): array
    {
        return array_map(static fn ($i) => 'syn'.chr(97+intdiv($i,676)).chr(97+intdiv($i,26)%26).chr(97+$i%26), range(0,$count-1));
    }

    public static function checkTurns(string $task, int $size, int $limit, \Closure $minute, \Closure $remaining): void
    {
        gc_collect_cycles(); gc_mem_caches(); memory_reset_peak_usage();
        $turns = 0; $start = hrtime(true);
        do {
            $minute(++$turns);
            $left = $remaining();
        } while ($left && $turns < $limit);
        $peak = memory_get_peak_usage(true);
        printf("%s %d, scheduled turns %d, peak %.1f MiB, %.2f seconds\n",$task,$size,$turns,$peak/1048576,(hrtime(true)-$start)/1e9);
        expect($peak < 128*1048576,"$task ($size) fits a 128 MiB worker");
        same(0,$left,"$task ($size) unfinished after $limit minutes");
    }

    /** Use the installed schedule, the queued handler and synthetic registrar ports in both guard fixtures. */
    public static function scheduled(AccountBinding $b, FakeClock $clock, Writer $writer, AccountBindings $readBindings): array
    {
        app(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class)->boot();
        $event = collect(app(Schedule::class)->events())->sole(fn ($e) => $e->description === 'domains-runtime');
        $listWire = OfferFixture::enomWire();
        $worker = new OfferWork($writer, $clock, new AccountReadBudget($clock, 40, 40),
            fn () => new OfferFeed(new Driver(new ReadAdapter($b, 'account-enom', 'fixture', $listWire), [])), fn () => 25);
        $scheduler = new OfferScheduler($worker, new HoldingObservationWork(
            new DomainObservation($readBindings,$clock,new AccountReadBudget($clock,48)), $clock), $clock, static fn () => null);
        $runtimePorts = new RuntimePorts;
        $runtimePorts->registerInitialManagedRecordObservations(fn ($kind) => $scheduler->tick(producer:$kind));
        $runtime = new RuntimeWork($clock,$runtimePorts);
        $minute = static function (int $turn = 0, ?\DateTimeImmutable $at = null) use ($event,$runtime,$clock): void {
            $clock->instant = $at ?? $clock->now()->modify('+1 minute');
            nativeFixtureClock($clock->instant);
            expect($event->isDue(app()),'The runtime is due each minute');
            Queue::fake();
            $event->run(app());
            $job = Queue::pushed(RunRuntime::class)->sole();
            $job->handle($runtime);
            app(\Illuminate\Bus\UniqueLock::class)->release($job);
        };
        // Avoid billing and notifying the same fixtures every minute. Each scenario enables its own queues.
        foreach (['domain','reminder','price_sync'] as $producer) {
            FairDueScan::save($producer,$b->serverId,['due_at'=>$clock->now()->getTimestamp()+86400]);
        }
        return [$scheduler,$listWire,$minute];
    }

    public static function enomWire(): Transport
    {
        return new class implements Transport {
            public array $calls = [];
            public array $extra = [];
            public string $currency = 'USD';
            public string $register = '10.0010';
            public string $renew = '11.0000';
            public string $enabled = 'true';
            public string $transfer = 'false';
            public bool $omit = false;
            /** Fields of the first row, .com, sent with another value or left out (null). */
            public array $com = [];
            public ?int $fail = null;
            public ?\Closure $during = null;
            public function send(EnomEnvironment $environment, ReadCommand $command, array $parameters, string $uid, string $token, int $timeoutMs): string
            {
                $this->calls[] = [$environment, $command, $parameters, $timeoutMs];
                if ($this->during !== null) { ($this->during)(); }
                $header = '<interface-response><Command>'.$command->value.'</Command><ErrCount>0</ErrCount><Done>true</Done>';
                if ($command === ReadCommand::Tlds) { return $header.'<TLDList><TLD>com</TLD><TLD>co.uk</TLD><TLD>pro</TLD><TLD>org</TLD>'.implode('',array_map(fn($name)=>"<TLD>$name</TLD>", $this->extra)).'</TLDList></interface-response>'; }
                $us = ($parameters['TLD'] ?? null) === 'us';
                if ($command === ReadCommand::TldInfo) {
                    if ($parameters['TLD'] === 'pe') {
                        return $header.'<tlds><tld><TLD>PE</TLD><ExtAttributes>False</ExtAttributes>'
                            .'<Registration><Unit>Year</Unit><Minimum>1</Minimum><Maximum>5</Maximum><DNSRequired>True</DNSRequired></Registration>'
                            .'<Renewal><AutoRenewOnly>False</AutoRenewOnly></Renewal></tld></tlds></interface-response>';
                    }
                    return $header.'<TLDs><TLD><TLD>'.$parameters['TLD'].'</TLD><Registration><Minimum>1</Minimum><Maximum>3</Maximum><Unit>year</Unit><DNSRequired>false</DNSRequired></Registration><ExtAttributes>'.($us || $parameters['TLD'] === 'app' ? 'true' : 'false').'</ExtAttributes><Renewal><AutoRenewOnly>false</AutoRenewOnly></Renewal></TLD></TLDs></interface-response>';
                }
                if ($command === ReadCommand::Attributes && $parameters['TLD'] === 'app') {
                    return $header.'<Attributes><Attribute><Name>app_agree</Name><Required>1</Required><IsChild>0</IsChild>'
                        .'<UserDefined>False</UserDefined><Options><Option><Value>Yes</Value></Option></Options></Attribute></Attributes></interface-response>';
                }
                if ($us && $command === ReadCommand::Attributes) {
                    // GetExtAttributes lists the country as a child without inline choices.
                    $fields = '';
                    foreach (['us_nexus'=>['C11','C31','C32'], 'global_cc_us'=>[], 'us_purpose'=>['P1','P2']] as $name=>$values) {
                        $options = '';
                        foreach ($values as $value) { $options .= "<Option><Value>$value</Value></Option>"; }
                        $fields .= "<Attribute><Name>$name</Name><UserDefined>False</UserDefined>"
                            .($values ? "<Required>1</Required><IsChild>0</IsChild><Options>$options</Options>"
                                : '<Required>0</Required><IsChild>1</IsChild><Options />').'</Attribute>';
                    }
                    return $header.'<Attributes>'.$fields.'</Attributes></interface-response>';
                }
                if ($command === ReadCommand::Attributes) { return $header.'<ResponseCount>0</ResponseCount></interface-response>'; }
                $years = $parameters['Years'];$rate=match($years){1=>$this->register,2=>'9.0000',5=>'8.0000',10=>'7.0000'};
                if ($this->fail === $years) { throw new \RuntimeException('Synthetic read failure.'); }
                // Recorded synthetic Text shape, including per-row currency (not just envelope currency).
                $body = "Command={$command->value}\nErrCount=0\nDone=true\nCount=3\n";
                foreach (['com', 'co.uk', 'pro'] as $i => $tld) {
                    $n = $i + 1;
                    $body .= "TLD$n=$tld\nCurrency$n={$this->currency}\nRegisterPrice$n=999.00\nResellerPriceRenew$n={$this->renew}\nRenewEnabled$n=true\nResellerPriceTran$n=12.0000\nTransferEnabled$n={$this->transfer}\n"
                        .'ResellerPriceRGP'.$n.'='.['com' => '160.00', 'co.uk' => '40.00', 'pro' => '0.00'][$tld]."\nRGPEnabled$n=".($tld === 'com' ? 'true' : 'false')."\n";
                    if (!$this->omit) { $body .= "ResellerPriceReg$n={$rate}\nRegisterEnabled$n={$this->enabled}\n"; }
                }
                foreach ($this->com as $field => $value) { $body = preg_replace("/^{$field}1=.*\n/m", $value === null ? '' : "{$field}1=$value\n", $body); }
                return $body;
            }
        };
    }
}
