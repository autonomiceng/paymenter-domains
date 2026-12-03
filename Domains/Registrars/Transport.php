<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars;

use Paymenter\Extensions\Servers\Domains\Data\SendFailure;

/** Only tests bind this interface. Production uses cURL, with DNS validation, pinning and a post-DNS deadline for RDAP. */
interface Transport
{
    /**
     * @param list<string> $headers
     * @return array{status: int, body: string, retry_after?: ?string}
     * @throws SendFailure If the reply did not arrive in full.
     */
    public function exchange(string $url, #[\SensitiveParameter] ?string $body, array $headers, int $timeoutMs, int $bodyLimit): array;
}
