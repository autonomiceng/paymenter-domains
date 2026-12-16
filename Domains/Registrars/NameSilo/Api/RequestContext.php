<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api;

enum RequestContext: string
{
    case Interactive = 'api';
    case Background = 'apibatch';
    /** Reads NameSilo's batch route refuses with code 107 "Invalid API operation" (OTE, 2026-12-16); its other reads succeed there. */
    public const API_ONLY_READS = ['contactList', 'dnsListRecords', 'dnsSecListRecords'];
    /** The one route rule: background work uses the batch route, except the reads it refuses. AdmittedTransport sends writes only there. */
    public static function route(string $command, bool $background): self
    { return $background && !in_array($command, self::API_ONLY_READS, true) ? self::Background : self::Interactive; }
}
