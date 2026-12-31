<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The one reader of a rendered domain page, for customers and staff.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Holding\{Customer\DomainStateInputs, Customer\DomainSummaries, History\DomainHistory};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainQueries, StaffDomainInputs};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{OperationQueries, RequestFacts};
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, DomainSheet, Plain, Reader, State};
/** A rendered domain or DNS records page as data, by the key each slot and row prints (DomainSheet); a key the page leaves out is not set.
 * Besides those, renew and pay are the head's one renewal button, restored the staff button that confirms a restore, notice the page notice, notices every notice in page order, and history the list of customer steps, or its one line while there are none. Ask for a state, a date or a link, not for words or markup.
 * text and links: what a reader sees, without editors, confirm steps and the "?". value: its first part. counts: the whole numbers a row's value gives, without its dates, smallest first. state: the key of the state or plain word shown.
 * places: on the customer's DNS records row, each place that keeps records in page order: its key, whether it is in use and where its button goes. lines: a listed value's lines, each with what is said under it.
 * dates: each time's datetime. invoice: the number named. links: where its links go. forms: where its forms post, editors included. actions: the staff actions its buttons run. facts: its typed facts (Fact::KINDS), by kind. opens: what the row opens now. blocked: it shows a control that does nothing.
 * @return array<string,array{text:string,value:?string,counts:list<int>,state:?string,dates:list<string>,invoice:?string,links:list<string>,forms:list<string>,actions:list<string>,facts:array<string,list<string>>,opens:?string,blocked:bool}> */
function domainPage(string $html): array
{
    $dom = new DOMDocument; @$dom->loadHTML('<?xml encoding="utf-8" ?>'.str_replace('<wbr>', '', $html)); $x = new DOMXPath($dom); $page = [];
    foreach ($x->query('//*[@data-domains-key]') as $node) {
        $key = $node->getAttribute('data-domains-key'); expect(!isset($page[$key]), 'The page prints '.$key.' once');
        $page[$key] = domainPageEntry($x, $node);
    }
    if ($notice = $x->query('//*[@data-piece="notice"][not(ancestor::*[@data-piece="sheet"])]')->item(0)) { $page['notice'] = domainPageEntry($x, $notice); }
    foreach ($x->query('//*[@data-piece="notice"]') as $notice) { $page['notices'][] = domainPageEntry($x, $notice); }
    if ($history = $x->query('//section[@id="history"]')->item(0)) { $page['history'] = array_map(fn ($step) => domainPageEntry($x, $step), iterator_to_array($x->query('.//li|.//*[@data-piece="list-empty"]', $history))); }
    // An answer nobody could read has no slot, so one with no key is found by its name or its answer.
    foreach ([DomainSheet::SLOTS['auto_pay'], DomainPage::autoPayWord(false), DomainPage::autoPayWord(false, true)] as $said) { same(0, $x->query('//text()[normalize-space(.)="'.$said.'"][not(ancestor::*[@data-domains-key]) and not(ancestor::dialog)]')->length, 'Auto Pay is said only in its slot: '.$said); }
    if (($state = $page['invoice']['state'] ?? null) && !in_array($page['status']['state'] ?? null, ['unpaid', 'processing'], true)) {
        expect(str_contains($page['invoice']['text'], DomainPage::invoiceWord($state)), 'The renewal invoice says the state it is in');
    }
    return $page;
}
function domainPageEntry(DOMXPath $x, DOMElement $node): array
{
    $seen = '[not(ancestor::dialog) and not(ancestor-or-self::*[@data-help]) and not(ancestor::style) and not(ancestor::script)]';
    $said = static fn (?DOMNode $n): string => $n === null ? '' : trim(preg_replace('/\s+/u', ' ', implode(' ', array_map(static fn ($t) => $t->nodeValue, iterator_to_array($x->query('descendant-or-self::text()'.$seen, $n))))));
    $read = static fn (string $path): array => array_map(static fn ($a) => $a->value, iterator_to_array($x->query($path, $node)));
    $facts = []; foreach ($x->query('.//*[@data-domains-fact]'.$seen, $node) as $fact) { $facts[$fact->getAttribute('data-domains-fact')][] = $said($fact); }
    $mounts = static function (DOMNodeList $clicks): array { preg_match_all("/mountAction\('(\w+)'/", implode(' ', array_map(static fn ($a) => $a->value, iterator_to_array($clicks))), $calls); return $calls[1]; };
    $calls = [1 => $mounts($x->query('.//@*[name()="wire:click"]', $node))];
    $shown = $x->query('.//*[*[@data-domains-place]]', $node)->item(0) ?? $x->query('.//*[@data-piece="value"]'.$seen, $node)->item(0) ?? $x->query('self::*[@data-piece="settings-row"]/*[2]', $node)->item(0);
    preg_match_all('/(?<![\w.:-])\d+(?![\w.:-])/', $shown === null ? '' : implode(' ', array_map(static fn ($t) => $t->nodeValue, iterator_to_array($x->query('.//text()[not(ancestor::time)]'.$seen, $shown)))), $counts); sort($counts[0]);
    $text = $said($node); $state = $node->getAttribute('data-domains-state') ?: null;
    // A slot's value follows its name; a row's is its value piece, or what follows its label.
    $value = $said($x->query('.//*[@data-piece="value"]'.$seen.'/*[1]', $node)->item(0) ?? $x->query('./dd/node()[normalize-space(.)][1]', $node)->item(0) ?? $x->query('self::*[@data-piece="settings-row"]/*[2]/node()[normalize-space(.)][1]', $node)->item(0) ?? $x->query('self::*[not(@data-piece)]/*[1]', $node)->item(0) ?? $node);
    foreach ([...State::cases(), ...Plain::cases()] as $case) { if ($case->label() === $value) { $state ??= $case->value; } }
    // Auto Pay on gives the day it charges, or says On. Off says why, or Off.
    if ($node->getAttribute('data-domains-key') === 'auto_pay') { expect(match ($state) { 'on' => $read('.//time'.$seen.'/@datetime') !== [] || $value === DomainPage::autoPayWord(true),
        'off' => in_array($value, [Plain::Off->label(), DomainPage::autoPayWord(false), DomainPage::autoPayWord(false, true)], true), default => false }, 'Auto Pay says the state it is in: '.$text); }
    $entry = ['text' => $text, 'value' => $value, 'counts' => array_map('intval', $counts[0]), 'state' => $state, 'dates' => $read('.//time'.$seen.'/@datetime'), 'invoice' => preg_match('/(?:INV-|#)\w+/', $text, $m) ? $m[0] : null,
        // Each place on the DNS records row: its key, whether it is in use, and where its own controls lead (links, then staff actions).
        'places' => array_map(static fn ($li) => [$li->getAttribute('data-domains-place'), $li->hasAttribute('data-domains-in-use'), [...array_map(static fn ($a) => $a->value, iterator_to_array($x->query('.//a/@href|.//form/@action', $li))), ...$mounts($x->query('.//@*[name()="wire:click"]', $li))]], iterator_to_array($x->query('.//*[@data-domains-place]', $node))),
        'links' => $read('descendant-or-self::a'.$seen.'/@href'), 'forms' => $read('.//form[not(ancestor::*[@data-domains-place])]/@action'), 'actions' => $calls[1], 'facts' => $facts, 'opens' => $node->getAttribute('data-domains-opens') ?: null,
        'blocked' => $x->query('descendant-or-self::*[@aria-disabled="true"][not(ancestor::dialog)]', $node)->length > 0];
    expect($entry['opens'] === null ? $entry['forms'] === [] && $x->query('self::*[@data-piece="settings-row"]//a[contains(@href,"?edit=")]', $node)->length === 0 : $x->query('.//a[@href]'.$seen.'|.//button[not(@disabled) and not(@aria-disabled="true")]'.$seen, $node)->length > 0, 'A row has the control it says it opens, and no form or edit link without one: '.$text);
    return $entry;
}
/** The stored domain's history as this reader gets it, newest first; only entries about $kind when one is named. */
function domainHistory(Domain $d, Reader $reader = Reader::Staff, ?string $kind = null): array
{
    $d = $d->fresh(); $entries = DomainHistory::entries($d, DomainStateInputs::one($d), $reader);
    return $kind === null ? $entries : array_values(array_filter($entries, static fn (array $e): bool => $e['kind'] === $kind));
}

/** The same scheduled order in customer History, the staff list, its alert count and the Requests list. */
function expectDailyOrderWait(Operation $op): void
{
    $domain = $op->domain()->firstOrFail();
    $customer = domainHistory($domain, Reader::Customer, $op->action)[0];
    $staff = domainHistory($domain, Reader::Staff, $op->action)[0];
    $request = RequestFacts::status($op);
    $inputs = StaffDomainInputs::for([$domain])[$domain->id];
    $status = DomainDecisions::status($domain, $inputs);
    $summary = (new DomainSummaries)->one($domain->service->user, $domain->id);
    $transfer = $op->action === 'transfer';
    same([$transfer ? 'pending_transfer' : 'pending_registration', $transfer ? 'domain.transfer' : 'domain.pending'],
        [$status['key'], $summary->stateKeys[0]], 'Staff and customer lists both show a pending order');
    same(['queued', 'queued', false, null, ObligationAlerts::CLEAR, 0], [
        $customer['outcome'], $staff['outcome'], $status['act'], $status['request'],
        ObligationAlerts::review($op, collect([$op]), $domain, app(Clock::class)->now()->getTimestamp()),
        DomainQueries::openAlertCount(Domain::whereKey($domain->id)),
    ], 'Both histories show automatic pickup without a staff task or an open alert');
    same([$request['reason'], [$request['reason']]], [$status['step'], $staff['lines']],
        'Staff see the same next try as on the request');
    $off = [OperationQueries::accountKey($op->server_id, $op->registrar_key, $op->account_fingerprint) => true];
    $paused = DomainDecisions::status($domain, ['accounts'=>$off] + $inputs);
    $account = Account::where('server_id', $op->server_id);
    $account->update(['processing_enabled'=>false]);
    try {
        same([RequestFacts::NOT_SENT, true, 1], [$paused['step'], $paused['act'], DomainQueries::openAlertCount(Domain::whereKey($domain->id))],
            'The disabled account needs staff attention in both the list and the count');
    } finally { $account->update(['processing_enabled'=>true]); }
    $inputs['alerts'] = [['code'=>'unknown_price', 'request'=>null]];
    $other = DomainDecisions::status($domain, $inputs);
    same([true, 'unknown_price'], [$other['act'], $other['alert']], 'The automatic wait never hides a separate alert');
}
