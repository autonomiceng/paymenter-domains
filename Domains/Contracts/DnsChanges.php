<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;

use App\Models\User;

/** Original owner-only API. Hosts supporting other changes or staff use DomainChanges. */
final class DnsChanges
{
    public static function preview(User $owner, int $domainId, #[\SensitiveParameter] ?array $before, #[\SensitiveParameter] ?array $after): array
    {
        return self::original(DomainChanges::Dns->preview($owner, (int)$owner->id, $domainId, compact('before', 'after')));
    }

    public static function submit(User $owner, int $domainId, string $reference, #[\SensitiveParameter] string $token): array
    {
        return self::original(DomainChanges::Dns->submit($owner, (int)$owner->id, $domainId, $reference, $token));
    }

    public static function status(User $owner, int $domainId, string $reference): array
    {
        return self::original(DomainChanges::Dns->status($owner, (int)$owner->id, $domainId, $reference));
    }

    private static function original(array $result): array
    {
        return array_intersect_key($result, array_flip(['state','reason','operation_id','change','token']));
    }
}
