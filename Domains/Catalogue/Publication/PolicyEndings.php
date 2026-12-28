<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Publication;

use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Models\SalesPolicy;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;

/** Input-bounded current policy reads. Never a price or eligibility cache. */
final class PolicyEndings
{
    public static function parse(string $input): array
    {
        $name = CanonicalName::normalize($input);
        return CanonicalName::parse($name, AccountPageReads::get(self::class, $name, static fn () => self::sold([$name])));
    }

    /** One read for the names a page is about to draw. A name that can't be read keeps its own refusal. */
    public static function share(array $names): void
    {
        $sold = array_flip(self::sold($names));
        foreach ($names as $name) { AccountPageReads::get(self::class, $name, static fn () => array_values(array_filter(self::candidates([$name]), static fn ($ending) => isset($sold[$ending])))); }
    }

    private static function sold(array $names): array
    { return SalesPolicy::whereIn('tld', self::candidates($names))->pluck('tld')->all(); }

    private static function candidates(array $names): array
    {
        $suffixes = [];
        foreach ($names as $name) {
            // Exclude the whole name: the existing match requires a preceding label and dot.
            while (($dot = strpos($name, '.')) !== false) {
                $name = substr($name, $dot + 1);
                $suffixes[$name] = true;
            }
        }
        return array_keys($suffixes);
    }
}
