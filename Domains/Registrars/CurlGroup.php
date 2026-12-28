<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars;

/**
 * A few reads at once in one request. Each read runs in its own Fiber, exactly as it runs alone (admission, preflight,
 * parsing). When its transport reaches the send, the cURL handle waits in one curl_multi and the next read starts.
 */
final class CurlGroup
{
    /** The most checks one search or one checkout sends to an account at once. */
    public const PAGE_READS = 6;
    private static ?\WeakMap $members = null;

    /** For transports, in place of curl_exec: the transfer result inside a group, or null outside one. */
    public static function send(object $handle): ?bool
    {
        $fiber = \Fiber::getCurrent();
        return $fiber !== null && isset(self::$members[$fiber]) ? (bool) \Fiber::suspend($handle) : null;
    }

    /**
     * Start the reads in order, at most $width at once. Yields each read's return value, or the \Throwable it threw,
     * under its key as it finishes. A read that suspends without a cURL handle resumes on the next pass.
     *
     * @param array<array-key, \Closure(): mixed> $reads
     */
    public static function run(array $reads, int $width): \Generator
    {
        self::$members ??= new \WeakMap;
        $multi = curl_multi_init(); $active = []; $ready = []; $sending = [];
        try {
            while ($reads || $active) {
                while ($reads && count($active) < $width) {
                    $key = array_key_first($reads); self::$members[$active[$key] = new \Fiber($reads[$key])] = true;
                    unset($reads[$key]); $ready[$key] = null;
                }
                foreach ($ready as $key => $value) {
                    unset($ready[$key]); $fiber = $active[$key];
                    try { $handle = $fiber->isStarted() ? $fiber->resume($value) : $fiber->start(); }
                    catch (\Throwable $error) { unset($active[$key]); yield $key => $error; continue; }
                    if ($fiber->isTerminated()) { unset($active[$key]); yield $key => $fiber->getReturn(); }
                    elseif ($handle instanceof \CurlHandle) { curl_multi_add_handle($multi, $handle); $sending[spl_object_id($handle)] = [$key, $handle]; }
                    else { $ready[$key] = null; }
                }
                if (!$sending) { continue; }
                curl_multi_exec($multi, $running);
                while (($done = curl_multi_info_read($multi)) !== false) {
                    [$key, $handle] = $sending[spl_object_id($done['handle'])]; unset($sending[spl_object_id($done['handle'])]);
                    curl_multi_remove_handle($multi, $handle); $ready[$key] = $done['result'] === CURLE_OK;
                }
                if (!$ready && curl_multi_select($multi, 0.1) === -1) { usleep(1000); }
            }
        } finally {
            foreach ($sending as [, $handle]) { curl_multi_remove_handle($multi, $handle); }
            curl_multi_close($multi);
        }
    }
}
