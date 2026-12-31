<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native locks and real Enom parsing must prove settlement after 25 physical reads.
declare(strict_types=1);
require __DIR__.'/Support/transfer-completion-enom-fixture.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
$op=$prepare(placeholderComFixtureName('full-budget-transfer-placeholder.com'));$sent=$state->calls;
$approveLiveHistory(9);
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,9*86400,'enom_transfer_v1'));
$observe->orders=17;$clock->instant=new DateTimeImmutable('@'.TransferPolling::deadline($op));
// A queued final check can run after the sweep has spent its entire allowance.
$minute = new AccountReadBudget($clock);
$limit = AccountReadBudget::turnLimit($binding, CallConsumer::Holding, $clock->now(), false);
$token = $minute->reserve($binding, RequestOrigin::Background, $limit);
$minute->release($binding, RequestOrigin::Background, $token);
$during = null;
$observe->during = static function () use ($binding, $clock, &$during): void {
    $during = AccountReadBudget::turnLimit($binding, CallConsumer::Holding, $clock->now(), false);
};
$r=$reconcile->run($op->id);
same('succeeded',$r->state,'A valid final pass requiring all 25 reads completes automatically');
same(25,count($observe->calls),'The terminal pass fits the original request budget, without a second scan');
same(23, $limit, 'The sweep leaves room for a full paid check in the 48-read minute');
same($limit, $during, 'The routine ceiling still protects the booked check when it is in flight');
same($sent,$state->calls,'Full-budget completion never resends the transfer');
echo "Full-budget terminal progress passed.\n";$nativeSuccessful=true;
