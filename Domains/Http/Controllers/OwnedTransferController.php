<?php
// Enom 444f31c DomainController::transfer; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Http\Controllers;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Services\Storefront;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Presentation\TransferWay;
/** Public entry only. Checks and native cart admission retain the storefront's independent proof. */
final readonly class OwnedTransferController
{
    public function __construct(private Storefront $storefront) {}
    public function show(Request $request)
    {
        $rows = array_column($this->storefront->endings(), null, 'tld');
        $endings = array_filter($rows, static fn ($row) => TransferWay::of($row) !== TransferWay::Off);
        $online = array_filter($endings, static fn ($row) => TransferWay::of($row) === TransferWay::Online);
        $names = array_keys($endings);
        $raw = $request->query('name');
        $raw = is_string($raw) ? substr($raw, 0, 300) : '';
        $parsed = $raw === '' ? ['sld' => null, 'ending' => null, 'error' => null] : StorefrontController::parseName($raw, $names);
        $chosen = $request->query('tld');
        $chosen = is_string($chosen) ? strtolower(trim($chosen)) : '';
        $requested = $parsed['ending'] ?? $chosen;
        $error = $request->query->has('name') && trim($raw) === '' ? 'Enter a domain name.' : $parsed['error'];
        if ($error === null && $requested !== '' && !isset($endings[$requested])) {
            $ending = strlen($requested) <= 190 && preg_match('/^[a-z0-9-]{1,63}(\.[a-z0-9-]{1,63})*$/D', $requested)
                ? $requested : null;
            if ($ending !== null && !isset($rows[$ending]) && $this->storefront->transferRequestable($ending)) {
                $endings[$ending] = ['tld' => $ending, 'transfersOn' => true];
            } else {
                $error = TransferWay::refusal($ending).' Contact support for help transferring this domain.';
            }
        }

        $preferred = isset($endings[$requested]) ? $requested : StorefrontController::defaultEnding(array_keys($online) ?: $names);
        $sld = $parsed['sld']; $selected = $endings[$preferred] ?? [];
        $way = TransferWay::of($selected);
        $quote = $error === null && $way === TransferWay::ByRequest && ($requested !== '' || $sld !== null);
        $quoteName = $quote && $sld !== null ? $sld.'.'.$preferred : null;
        $results = $sld !== null && $error === null && $way === TransferWay::Online
            ? [['domain' => $sld.'.'.$preferred, 'sld' => $sld, 'tld' => $preferred, 'status' => 'idle', 'testEnvironment' => $selected['testEnvironment']]] : [];
        return view('domains::transfer', compact('endings', 'online', 'rows', 'preferred', 'sld', 'error', 'quote', 'quoteName', 'results') + [
            'name' => $raw, 'testEnvironment' => $this->storefront->testEnvironment($rows), 'checkKey' => FormKeys::issue($request, 'search'),
        ]);
    }
}
