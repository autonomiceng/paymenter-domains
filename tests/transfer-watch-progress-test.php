<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native locks and real Enom parsing must prove settlement after 25 physical reads.
declare(strict_types=1);
require __DIR__.'/Support/transfer-completion-enom-fixture.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
$op=$prepare(placeholderComFixtureName('full-budget-transfer-placeholder.com'));$sent=$state->calls;
$approveLiveHistory(9);
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,9*86400,'enom_transfer_v1'));
$observe->orders=17;$clock->instant=new DateTimeImmutable('@'.TransferPolling::deadline($op));
$r=$reconcile->run($op->id);
same('succeeded',$r->state,'A valid final pass requiring all 25 reads completes automatically');
same(25,count($observe->calls),'The terminal pass fits the original request budget, without a second scan');
same($sent,$state->calls,'Full-budget completion never resends the transfer');
echo "Full-budget terminal progress passed.\n";$nativeSuccessful=true;
