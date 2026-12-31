<?php
// Native worker admission after a sealed local refusal. The Enom wire is synthetic.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\{QueueManager, Worker, WorkerOptions};
use Illuminate\Queue\Connectors\DatabaseConnector;
use Illuminate\Support\Facades\{Auth, DB, Queue};
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionResult, OperationAttempts, OperationClaims, StepKey,
};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDispatch, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{LiveActivation, CallReservations};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{OperationQueries, RequestFacts, StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;

$transferEnvironment = 'live';
$purchaseReply = static function (array $form): string {
    same(0, DB::transactionLevel(), 'Purchase fixture requests stay outside financial locks');
    same('https://reseller.enom.com/interface.asp', $GLOBALS['enomWire']['options'][CURLOPT_URL], 'Purchase uses the Live route');
    $command = $form['Command'];
    $body = match ($command) {
        'Check' => '<Domains><Domain><Name>'.$form['SLD'].'.'.$form['TLD'].'</Name><RRPCode>210</RRPCode>'
            .'<IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP></Domain></Domains>',
        'GetBalance' => '<AvailableBalance>100.00</AvailableBalance>',
        'PE_GetProductPrice' => '<ProductPrice><ProductEnabled>true</ProductEnabled><Price>10.0000</Price></ProductPrice>',
        'Purchase' => '<RRPCode>200</RRPCode><OrderID>1234</OrderID><ExpirationDate>2027-10-21</ExpirationDate>',
        default => throw new LogicException('Unreviewed Purchase fixture command '.$command),
    };
    return '<interface-response><Command>'.$command.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
};
require __DIR__.'/Support/enom-transfer-setup.php';
require_once __DIR__.'/Support/attempt-phase.php';
same([0, 0, 0], [App\Models\Order::count(), App\Models\Invoice::count(), Operation::count()],
    'Purchase starts before any native orders, invoices or registrar operations');

$reset();
config(['domains.enom_live.accounts.live-uid.daily_spend_limit_usd' => '300.00']);
$write('processing', ['enabled' => true, 'confirmed' => true]);
$write('publish', [], $tld->id);
$product = app(NativeCatalogue::class)->product($tld->fresh(), 'register');
expect($product !== null, 'Synthetic Live registration is active');
$setTime = static function (DateTimeImmutable $time) use ($clock): void {
    $clock->at = $time;
    Carbon\Carbon::setTestNow($time);
    Carbon\CarbonImmutable::setTestNow($time);
};
$wire = static function (bool $funded = true, string $registrationPrice = '10.0000') use ($reset, $setupReply): void {
    $reset();
    $GLOBALS['enomWire']['reply'] = static function (array $form) use ($setupReply, $funded, $registrationPrice): string {
        $reply = $setupReply($form);
        return match ($form['Command']) {
            'GetBalance' => $funded ? $reply : str_replace('<AvailableBalance>100.00</AvailableBalance>', '<AvailableBalance>0.01</AvailableBalance>', $reply),
            'PE_GetProductPrice' => str_replace('<Price>10.0000</Price>', '<Price>'.$registrationPrice.'</Price>', $reply),
            default => $reply,
        };
    };
};
$run = static fn (Operation $order) => (new RunOperation($order->id))->handle(app(RuntimeWork::class));
$purchases = static fn (): int => array_count_values(array_column($GLOBALS['enomWire']['forms'], 'Command'))['Purchase'] ?? 0;
$credit = static fn (): int => PricingRule::minor((string) (App\Models\Credit::where('user_id', $user->id)
    ->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$processing = static fn (bool $enabled) => DB::table('domains_accounts')->where('id', $a->id)->update(['processing_enabled' => $enabled]);
$pauseOrders = false;
$afterFunds = null;
DB::listen(static function ($query) use (&$pauseOrders, &$afterFunds, $processing): void {
    if ($pauseOrders && DB::transactionLevel() === 0 && str_starts_with($query->sql, 'select * from "domains_accounts"')) {
        $pauseOrders = false;
        $processing(false);
    }
    if ($afterFunds && str_starts_with($query->sql, 'update "domains_operations"')
        && str_contains($query->sql, '"deadline_at"')) {
        DB::afterCommit($afterFunds);
        $afterFunds = null;
    }
});

$resumeThroughQueue = static function (Operation $order, DateTimeImmutable $at) use ($clock, $setTime, $wire, $processing, $purchases): array {
    $previous = Queue::getFacadeRoot();
    $queue = new QueueManager(app());
    $queue->addConnector('database', static fn () => new DatabaseConnector(app('db')));
    $worker = new Worker($queue, app('events'), app(ExceptionHandler::class), static fn () => false);
    $options = new WorkerOptions(sleep: 0, maxTries: 1);
    $name = 'purchase-admission-witness';
    $default = config('queue.default');
    $defaultName = config('queue.connections.database.queue');
    config(['queue.default' => 'database', 'queue.connections.database.queue' => $name]);
    $jobs = DB::table('jobs')->where('queue', $name);
    Queue::swap($queue);
    try {
        $setTime($at);
        $wire();
        $window = AcquisitionResult::window($order);
        DB::transaction(static function () use ($order, $jobs): void {
            app(RuntimeDispatch::class)->enqueue($order->id);
            app(RuntimeDispatch::class)->enqueue($order->id);
            same(0, $jobs->count(), 'No wake is published before the transaction commits');
        });
        $published = $jobs->count();
        $processing(false);
        $worker->runNextJob('database', $name, $options);
        $paused = [$jobs->count(), $order->fresh()->state, $order->fresh()->safe_code, $purchases()];
        $processing(true);
        $setTime($clock->now()->modify('+10 seconds'));
        app(RuntimeDispatch::class)->enqueue($order->id);
        $resumed = $jobs->count();
        $worker->runNextJob('database', $name, $options);
        $sealed = $order->fresh()->acquisitionSealWindow();
        return [$published, $paused, $resumed, $purchases(),
            $window !== null && $sealed === [
                'authority_id' => $window->authorityId,
                'start' => OperationAttempts::at($window->start),
                'end' => OperationAttempts::at($window->effectiveEnd()),
            ]];
    } finally {
        Queue::swap($previous);
        config(['queue.default' => $default, 'queue.connections.database.queue' => $defaultName]);
    }
};

$wire();
$cart = commerceCart($user);
$name = placeholderComFixtureName('live-registration-withdrawn-at-wire-placeholder.com');
commerceAdd($cart, $product, $name);
commerceCheckout($user, $cart)->assertHasNoErrors();
$withdrawnOrder = Domain::where('domain', $name)->sole()->operations()->sole();
App\Helpers\ExtensionHelper::addPayment($withdrawnOrder->invoice_id, null, $withdrawnOrder->amount);
$receipt = $server->settings()->where('key', LiveActivation::KEY)->sole();
$reviewed = $receipt->value;
$withdrew = false;
config(['domains.provider_send_guard' => static function ($registrar, $environment, $command) use ($receipt, $reviewed, &$withdrew): void {
    if ($command === 'Purchase') {
        $receipt->delete();
        $withdrew = true;
    }
}]);
try {
    $run($withdrawnOrder);
    $withdrawnOrder->refresh();
    $actual = [$withdrew, $purchases(), $withdrawnOrder->state, $withdrawnOrder->acquisitionAttemptFacts()?->sendState->value];
    same([true, 0, 'held', 'definitely_unsent'], $actual,
        'An approval withdrawn after credentials prevents Purchase and retains unsent proof '.json_encode($actual));
} finally {
    config(['domains.provider_send_guard' => null]);
    $receipt->value = $reviewed;
    $receipt->save();
}

// A failed query is our own database, never an answer about the account: the paid order stays unsent with no hold, and the next worker buys it.
$broken = null;
DB::connection()->beforeExecuting(static function (string $sql) use (&$broken): void {
    if ($broken === null || array_diff($broken, array_map(static fn (array $frame): string => basename($frame['file'] ?? '', '.php'),
        debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))) !== []) { return; }
    $broken = null;
    throw new Illuminate\Database\QueryException('sqlite', $sql, [], new PDOException('Synthetic lock timeout'));
});
$fail = static function (array $files, Operation $order) use (&$broken, $run, $purchases): array {
    [$broken, $thrown] = [$files, null];
    try { $run($order); } catch (Throwable $error) { $thrown = $error::class; }
    $order->refresh();
    return [$thrown, $broken, $order->state === 'held', $order->safe_code, $purchases()];
};
$unsent = [Illuminate\Database\QueryException::class, null, false, null, 0];
foreach (['account' => ['EnomLive', 'WriteAcceptance']] as $case => $files) {
    $wire();
    $cart = commerceCart($user);
    $name = placeholderComFixtureName('live-database-error-'.str_replace(' ', '-', $case).'-placeholder.com');
    commerceAdd($cart, $product, $name);
    commerceCheckout($user, $cart)->assertHasNoErrors();
    $order = Domain::where('domain', $name)->sole()->operations()->sole();
    App\Helpers\ExtensionHelper::addPayment($order->invoice_id, null, $order->amount);
    same($unsent, $fail($files, $order), 'A database error in the '.$case.' check leaves the paid order unsent and unheld');
    $setTime($clock->now()->modify('+361 seconds'));
    $run($order);
    same([1, true], [$purchases(), $order->fresh()->acquisitionAttemptFacts()?->sealed()], 'The next worker buys it once');
}
// After the seal only the reservation says whether the Purchase left: unspent, the order keeps the send check's staff release.
$wire();
$cart = commerceCart($user);
$name = placeholderComFixtureName('live-database-error-at-send-placeholder.com');
commerceAdd($cart, $product, $name);
commerceCheckout($user, $cart)->assertHasNoErrors();
$order = Domain::where('domain', $name)->sole()->operations()->sole();
App\Helpers\ExtensionHelper::addPayment($order->invoice_id, null, $order->amount);
same([null, null, true, 'enom_test_call_cap', 0], $fail(['EnomLive', 'Registration'], $order), 'A database error at the final check holds the order as not sent');
$setTime($clock->now()->modify('+361 seconds'));
Auth::setUser($staff);
(new StaffOperations($clock))->run($staff, $order->domain_id, $order->id, 'release', StaffOperationReview::ticket($staff->id, $order->domain_id,
    $order->id, 'release', StaffOperationReview::stamp($order, $order->domain), $clock), 'The database error came before the send');
$GLOBALS['enomWire']['during'] = static function (array $form): void {
    if ($form['Command'] === 'Purchase') { throw new Illuminate\Database\QueryException('sqlite', 'select 1', [], new PDOException('Synthetic lock timeout')); }
};
$run($order);
$setTime($clock->now()->modify('+361 seconds'));
$run($order);
same([1, 'uncertain', 'possibly_sent'], [$purchases(), $order->fresh()->state, $order->fresh()->acquisitionAttemptFacts()->sendState->value],
    'The released order is sent once, and the same error after the send never sends it again');
// A daily limit stops the local reservation, never the next fully checked attempt.
foreach (['calls', 'price', 'next day'] as $limitCase) {
    $wire();
    $cart = commerceCart($user);
    $name = placeholderComFixtureName('live-daily-'.str_replace(' ', '-', $limitCase).'-placeholder.com');
    commerceAdd($cart, $product, $name);
    commerceCheckout($user, $cart)->assertHasNoErrors();
    $order = Domain::where('domain', $name)->sole()->operations()->sole();
    App\Helpers\ExtensionHelper::addPayment($order->invoice_id, null, $order->amount);
    $cap = 'domains.enom_live.accounts.live-uid.daily_call_cap';
    $allowed = config($cap);
    config([$cap => (int) DB::table(EnomLiveCallSchema::TABLE)->where('day', CallReservations::day())->value('used')]);
    $run($order);
    $order->refresh();
    same(['held', 0, null], [$order->state, $purchases(), AcquisitionResult::continuation($order)->deadlineAt],
        'A call limit sends nothing and starts no refund clock');
    Auth::setUser($staff);
    $waitingFacts = RequestFacts::for($order);
    $counts = OperationQueries::statusCounts(Operation::whereKey($order->id), ['queued','on_hold','under_review','in_progress']);
    same(['queued'=>1,'on_hold'=>0,'under_review'=>0,'in_progress'=>0], $counts, 'Only the queued filter finds an order waiting for the daily limit');
    same(RequestFacts::STATUSES['queued'][0], RequestFacts::status($order)['label'], 'The filter matches the displayed status');
    same($clock->now()->modify('+15 minutes')->getTimestamp(), RequestFacts::nextTry($order), 'Staff see the next capacity check');
    expect(isset($waitingFacts['cost']) && $waitingFacts['cost_sub'] === null,
        'A paid order waiting for capacity shows the saved estimate as its cost without a read failure');
    if ($limitCase !== 'next day') { config([$cap => $allowed]); }
    $setTime($limitCase === 'next day' ? $clock->now()->modify('tomorrow') : $clock->now()->modify('+901 seconds'));
    Auth::setUser($staff);
    installedOfferEvidence($binding, $clock);
    $wire(registrationPrice: $limitCase === 'price' ? '20.0000' : '10.0000');
    $run($order);
    $run($order);
    config([$cap => $allowed]);
    if ($limitCase === 'price') {
        same([0, 'registrar_price_increased'], [$purchases(), $order->fresh()->safe_code], 'Higher cost still stops a recovered order');
    } else {
        same(1, $purchases(), 'Restored Live capacity lets the worker buy the paid order exactly once: '.$limitCase);
        same(0, $order->fresh()->policy['balance_retry']['tries'], 'Waking a daily hold uses no retry');
    }
}

$observed = [];
$day = $clock->now()->modify('+2 days');
foreach (['funded', 'shortfall', 'deferred-live', 'deferred-expired', 'orders-scheduler', 'orders-job', 'orders-expired',
    'balance-resume-funded', 'balance-resume-short', 'balance-deadline-paused',
    'balance-response-at-cutoff', 'balance-timely-local-refusal', 'balance-real-wake', 'balance-funded-price'] as $index => $case) {
    $setTime($day->modify('+'.(4 * $index).' days'));
    $wire();
    Auth::setUser($staff);
    installedOfferEvidence($binding, $clock);
    \Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at' => $clock->now()->getTimestamp()]);
    $cart = commerceCart($user);
    $name = placeholderComFixtureName('live-admission-'.$case.'-placeholder.com');
    commerceAdd($cart, $product, $name);
    commerceCheckout($user, $cart)->assertHasNoErrors();
    $order = Domain::where('domain', $name)->sole()->operations()->sole();
    App\Helpers\ExtensionHelper::addPayment($order->invoice_id, null, $order->amount);
    $setTime($clock->now()->modify('+31 seconds'));
    Auth::setUser($staff);
    installedOfferEvidence($binding, $clock);
    // Let the seal commit, then end the job before the transport consumes its grant.
    $atSeal = AttemptPhase::arm($order->id, new StepKey('register', 1), 'seal', static fn () => $setTime($clock->now()->modify('+'.RunOperation::EXECUTION_SECONDS.' seconds')));
    $run($order);
    $sealed = $atSeal->fired('The job ends after this order\'s seal, before its grant is spent');
    $order->refresh();
    same(['held', 'acquisition_definitely_unsent', 0, null, get_object_vars($sealed)], [$order->state, $order->safe_code, $purchases(),
        $order->acquisitionAttemptFacts()?->grantConsumedAt, get_object_vars($order->acquisitionAttemptFacts()->token)], 'A completed seal with an unused grant proves local refusal on that attempt');
    $refused = $order->acquisitionAttemptFacts()->token;
    $funding = $order->acquisitionAttempt()->claimFunding();
    // The first claim's 300-second window has ended when staff authorize Release.
    $releaseAt = $clock->now()->modify('+301 seconds');
    $setTime($releaseAt);
    Auth::setUser($staff);
    $ticket = StaffOperationReview::ticket($staff->id, $order->domain_id, $order->id, 'release',
        StaffOperationReview::stamp($order, $order->domain), $clock);
    (new StaffOperations($clock))->run($staff, $order->domain_id, $order->id, 'release', $ticket, 'Retry the proved-unsent order');

    if (str_starts_with($case, 'balance-')) {
        $wire(false);
        $run($order);
        $order->refresh();
        same(['held', 'registrar_balance_insufficient', 0], [$order->state, $order->safe_code, $purchases()],
            'The installed worker confirms the first shortfall before the Orders pause');
        $firstWait = $clock->now();
        $deadline = $firstWait->modify('+3 days');
        Auth::setUser($staff);
        $offered = HeldRelease::offered($order, $firstWait);
        $review = StaffOperationReview::ticket($staff->id, $order->domain_id, $order->id, 'release',
            StaffOperationReview::stamp($order, $order->domain), $clock);
        $refusedRelease = false;
        try {
            (new StaffOperations($clock))->run($staff, $order->domain_id, $order->id, 'release', $review, 'Release an automatic wait');
        } catch (DomainException) {
            $refusedRelease = true;
        }
        $lateResponse = $case === 'balance-response-at-cutoff';
        $localRefusal = $case === 'balance-timely-local-refusal';
        $queuedWake = $case === 'balance-real-wake';
        $setTime($deadline->modify($queuedWake ? '-5 minutes' : '-120 seconds'));
        Auth::setUser($staff);
        installedOfferEvidence($binding, $clock);
        expect(app(OperationClaims::class)->readmitBalance($order->id), 'The last automatic wait admits one replacement before day three');
        if ($queuedWake) {
            $observed[$case] = $resumeThroughQueue($order->fresh(), $clock->now()->modify('+245 seconds'));
            continue;
        }
        if ($case === 'balance-funded-price') {
            $before = $credit();
            $wire(registrationPrice: '90.0000');
            $run($order);
            $held = $order->fresh();
            $shortfall = AcquisitionResult::continuation($held)->deadlineAt;
            $setTime($deadline);
            FundsWaits::sweep($a->fresh(), $clock->now());
            FundsWaits::sweep($a->fresh(), $clock->now());
            $current = $order->fresh();
            $observed[$case] = [
                'preflight_hold' => [$held->state, $held->safe_code],
                'start_cleared' => $shortfall === null,
                'after_sweeps' => [$current->state, $current->safe_code],
                'credit_unchanged' => $credit() === $before,
                'registrar_sends' => $purchases(),
            ];
            continue;
        }
        if ($lateResponse || $localRefusal) {
            $before = $credit();
            $setTime($deadline->modify('-5 seconds'));
            $wire();
            if ($lateResponse) {
                $GLOBALS['enomWire']['during'] = static function (array $form) use ($setTime, $deadline): void {
                    if ($form['Command'] === 'GetBalance') { $setTime($deadline); }
                };
            } else {
                $afterFunds = static function () use ($processing, $setTime, $deadline): void {
                    $processing(false);
                    $setTime($deadline);
                };
            }
            $run($order);
            $setTime($deadline);
            FundsWaits::sweep($a->fresh(), $clock->now());
            FundsWaits::sweep($a->fresh(), $clock->now());
            $expectedCredit = $lateResponse ? PricingRule::minor($order->amount) : 0;
            $current = $order->fresh();
            $observed[$case] = [$purchases(), $current->state, $current->safe_code, $credit() - $before === $expectedCredit,
                $afterFunds === null];
            $afterFunds = null;
            $processing(true);
            continue;
        }
        $processing(false);
        $wire(false);
        $run($order);
        same(['held', 'processing', 0], [$order->fresh()->state, $order->fresh()->safe_code, $purchases()],
            'A delivered job observes Orders off before the replacement claim');
        $before = $credit();
        $scheduled = null;
        if ($case !== 'balance-deadline-paused') {
            $processing(true);
            $setTime($deadline->modify('-90 seconds'));
            $wire($case === 'balance-resume-funded');
            if ($case === 'balance-resume-funded') {
                Queue::fake([RunOperation::class]);
                app(RuntimeDispatch::class)->enqueue($order->id);
                $wakes = Queue::pushed(RunOperation::class, static fn (RunOperation $job) => $job->operationId === $order->id);
                $scheduled = $wakes->count();
                foreach ($wakes as $job) { $job->handle(app(RuntimeWork::class)); }
            } else {
                $run($order);
            }
        }
        $setTime($deadline);
        FundsWaits::sweep($a->fresh(), $clock->now());
        FundsWaits::sweep($a->fresh(), $clock->now());
        $funded = $case === 'balance-resume-funded';
        $observed[$case] = [$offered, $refusedRelease, $scheduled, $purchases(),
            $funded ? in_array($order->fresh()->state, ['pending', 'succeeded'], true) : $order->fresh()->state,
            $credit() - $before === ($funded ? 0 : PricingRule::minor($order->amount))];
        $processing(true);
        continue;
    }

    if (in_array($case, ['funded', 'shortfall'], true)) {
        $wire(false);
        $run($order);
        $order->refresh();
        same(['held', 'registrar_balance_insufficient', 0], [$order->state, $order->safe_code, $purchases()],
            'The released worker confirms a real registrar shortfall');
        $firstWait = $clock->now();
        $setTime($firstWait->modify('+899 seconds'));
        $wire($case === 'funded');
        $run($order);
        same(['held', 0], [$order->fresh()->state, $purchases()], 'The earliest retry observes the 900-second pacing');
        $setTime($firstWait->modify('+901 seconds'));
        Auth::setUser($staff);
        installedOfferEvidence($binding, $clock);
        $run($order);
        $order->refresh();
        if ($case === 'funded') {
            $observed[$case] = [$purchases(), $order->acquisitionAttemptFacts()->token != $refused,
                $order->acquisitionAttempt()->claimFunding() === $funding];
        } else {
            $before = $credit();
            $setTime($firstWait->modify('+3 days +1 second'));
            FundsWaits::sweep($a->fresh(), $clock->now());
            FundsWaits::sweep($a->fresh(), $clock->now());
            $observed[$case] = [$order->fresh()->state, $purchases(), $credit() - $before === PricingRule::minor($order->amount)];
        }
        continue;
    }

    $wire();
    if (str_starts_with($case, 'deferred-')) {
        $limiter = Runtime::limiter();
        $readSlots = [];
        // Interactive reads take every place once the released order's new claim commits.
        $atClaim = AttemptPhase::arm($order->id, new StepKey('register', 1), 'claim', static function () use ($limiter, $binding, &$readSlots): void {
            try { while (true) { $readSlots[] = $limiter->acquire($binding, RequestOrigin::Interactive); } } catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) {}
        });
        try {
            $run($order);
            $claimed = $atClaim->fired('Interactive reads take every place after the released order\'s new claim');
            $order->refresh();
            same(['queued', 'write_rate_limited', 0, true, get_object_vars($claimed)], [$order->state, $order->safe_code, $purchases(),
                $order->acquisitionAttemptFacts()->released, get_object_vars($order->acquisitionAttemptFacts()->token)], 'Read deferral retires that claim before any purchase');
        } finally {
            foreach ($readSlots as $readSlot) { $limiter->release($binding, RequestOrigin::Interactive, $readSlot); }
        }
    } else {
        $pauseOrders = true;
        $run($order);
        $order->refresh();
        same([false, 'held', 'processing', 0, true], [$pauseOrders, $order->state, $order->safe_code, $purchases(),
            $order->acquisitionAttemptFacts()->token == $refused], 'Orders pause leaves the Release ready and sends nothing');
        $run($order);
        same(0, $purchases(), 'Redelivery sends nothing while Orders is paused');
        $processing(true);
    }
    $prior = $order->acquisitionAttemptFacts()->token;
    $expired = str_ends_with($case, '-expired');
    $setTime($releaseAt->modify($expired ? '+301 seconds' : '+31 seconds'));
    $wire();
    $scheduled = null;
    if ($case === 'orders-scheduler') {
        Queue::fake([RunOperation::class]);
        app(RuntimeDispatch::class)->enqueue($order->id);
        $jobs = Queue::pushed(RunOperation::class, static fn (RunOperation $job) => $job->operationId === $order->id);
        $scheduled = $jobs->count();
        foreach ($jobs as $job) { $job->handle(app(RuntimeWork::class)); }
    } else {
        $run($order);
    }
    $order->refresh();
    $run($order);
    $observed[$case] = $expired
        ? [$order->state, $order->safe_code, $purchases(), $order->acquisitionAttemptFacts()->token == $prior]
        : [$purchases(), $order->acquisitionAttemptFacts()->token != $prior, $order->acquisitionAttempt()->claimFunding() === $funding, $scheduled];
}

same([
    'funded' => [1, true, true],
    'shortfall' => ['rejected', 0, true],
    'deferred-live' => [1, true, true, null],
    'deferred-expired' => ['held', 'acquisition_definitely_unsent', 0, true],
    'orders-scheduler' => [1, true, true, 1],
    'orders-job' => [1, true, true, null],
    'orders-expired' => ['held', 'acquisition_definitely_unsent', 0, true],
    'balance-resume-funded' => [false, true, 1, 1, true, true],
    'balance-resume-short' => [false, true, null, 0, 'rejected', true],
    'balance-deadline-paused' => [false, true, null, 0, 'rejected', true],
    'balance-response-at-cutoff' => [0, 'rejected', 'registrar_balance_insufficient', true, true],
    'balance-timely-local-refusal' => [0, 'held', 'processing', true, true],
    'balance-real-wake' => [1, [0, 'held', 'processing', 0], 1, 1, true],
    'balance-funded-price' => [
        'preflight_hold' => ['held', 'registrar_price_increased'],
        'start_cleared' => true,
        'after_sweeps' => ['held', 'registrar_price_increased'],
        'credit_unchanged' => true,
        'registrar_sends' => 0,
    ],
], $observed, 'Purchase admission and financial outcomes follow the retained authorization '.json_encode($observed, JSON_THROW_ON_ERROR));
same(0, $purchaseRdapCalls, 'Purchase never calls the RDAP transport');
$nativeSuccessful = true;
