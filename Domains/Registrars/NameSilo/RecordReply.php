<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;

/** The bounded decode DNS and DS replies share. Each checks its own envelope. */
final class RecordReply
{
    /** JSON object duplicates would otherwise silently erase records, IDs or completeness metadata. */
    public static function decode(#[\SensitiveParameter] string $body): mixed
    {
        if (strlen($body) > 1048576) { throw new \DomainException; }
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{}\[\]]/s', $body, $tokens, PREG_OFFSET_CAPTURE);
        $stack = [];
        foreach ($tokens[0] as [$token, $offset]) {
            if ($token === '{' || $token === '[') { $stack[] = []; }
            elseif ($token === '}' || $token === ']') { array_pop($stack); }
            elseif ($stack && preg_match('/\G\s*:/', $body, $unused, 0, $offset + strlen($token))) {
                $key = json_decode($token, true, 24, JSON_THROW_ON_ERROR);
                $top = count($stack) - 1;
                if (isset($stack[$top][$key])) { throw new \DomainException; }
                $stack[$top][$key] = true;
            }
        }
        return json_decode($body, false, 24, JSON_THROW_ON_ERROR);
    }
}
