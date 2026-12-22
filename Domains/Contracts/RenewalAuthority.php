<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use App\Models\Service;

/** Retained renewal Auto Pay authority for the payment gateway. Resolve it from the container; Domains binds it at registration. */
interface RenewalAuthority
{
    /** Current authority, outside payment locks; null denies and an error is thrown. Recheck with renewalAutoPayStillAllowed before confirmation.
     * @return array{service_id:int,agreement_id:int,operation_id:int,operation_key:string,generation:int,cutoff:int}|null */
    public function renewalAutoPayContext(int $invoiceId): ?array;
    /** Plain-read final check under the gateway's payment locks; false denies, and an error is thrown and grants no debit. A page that
     * only shows the next try asks inside a transaction without those locks; outside any transaction the answer is false. */
    public function renewalAutoPayStillAllowed(int $invoiceId, array $expected): bool;
    /** Saved renewal calendar fields and the next issue date, without granting authority. */
    public function calendar(Service $service, array $dates): array;
}
