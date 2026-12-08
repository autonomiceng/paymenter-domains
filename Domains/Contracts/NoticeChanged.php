<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;

/** Dispatched after commit when a customer notice may be due. Read the facts with Notices::noticeFacts; this carries none. */
final readonly class NoticeChanged
{
    /** $kind is 'domain' (registration; $ref is the holding) or 'renewed', 'lock' or 'nameservers' ($ref is the request). */
    public function __construct(public int $serviceId, public string $kind, public int $ref) {}
}
