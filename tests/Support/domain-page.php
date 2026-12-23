<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The one reader of a rendered domain page, for customers and staff.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, Plain, State};
/** A rendered domain or DNS records page as data, by the key each slot and row prints (DomainSheet); a key the page leaves out is not set.
 * Besides those, renew is the Renew now button, notice the page notice, and history the list of customer steps. Ask for a state, a date or a link, not for words or markup.
 * text: what a reader sees, without editors, confirm steps and the "?". value: its first part. state: the key of the state or plain word shown.
 * dates: each time's datetime. invoice: the number named. links: where its links go. forms: where its forms post, editors included. opens: what the row opens now. blocked: it shows a control that does nothing.
 * @return array<string,array{text:string,value:?string,state:?string,dates:list<string>,invoice:?string,links:list<string>,forms:list<string>,opens:?string,blocked:bool}> */
function domainPage(string $html): array
{
    $dom = new DOMDocument; @$dom->loadHTML('<?xml encoding="utf-8" ?>'.str_replace('<wbr>', '', $html)); $x = new DOMXPath($dom); $page = [];
    foreach ($x->query('//*[@data-domains-key]') as $node) {
        $key = $node->getAttribute('data-domains-key'); expect(!isset($page[$key]), 'The page prints '.$key.' once');
        $page[$key] = domainPageEntry($x, $node);
    }
    if ($notice = $x->query('//*[@data-piece="notice"][not(ancestor::*[@data-piece="sheet"])]')->item(0)) { $page['notice'] = domainPageEntry($x, $notice); }
    if ($history = $x->query('//section[@id="history"]')->item(0)) { $page['history'] = array_map(fn ($step) => domainPageEntry($x, $step), iterator_to_array($x->query('.//li', $history))); }
    return $page;
}
function domainPageEntry(DOMXPath $x, DOMElement $node): array
{
    $seen = '[not(ancestor::dialog) and not(ancestor-or-self::*[@data-help]) and not(ancestor::style) and not(ancestor::script)]';
    $said = static fn (?DOMNode $n): string => $n === null ? '' : trim(preg_replace('/\s+/u', ' ', implode(' ', array_map(static fn ($t) => $t->nodeValue, iterator_to_array($x->query('descendant-or-self::text()'.$seen, $n))))));
    $read = static fn (string $path): array => array_map(static fn ($a) => $a->value, iterator_to_array($x->query($path, $node)));
    $text = $said($node); $state = $node->getAttribute('data-domains-state') ?: null;
    // A slot's value follows its name; a row's is its value piece.
    $value = $said($x->query('.//*[@data-piece="value"]'.$seen.'/*[1]', $node)->item(0) ?? $x->query('./dd/node()[normalize-space(.)][1]', $node)->item(0) ?? $x->query('self::*[not(@data-piece)]/*[1]', $node)->item(0) ?? $node);
    foreach ([...State::cases(), ...Plain::cases()] as $case) { if ($case->label() === $value) { $state ??= $case->value; } }
    if ($node->getAttribute('data-domains-key') === 'invoice') { expect($state === null || str_contains($text, DomainPage::invoiceWord($state)), 'The invoice says the state it is in: '.$text); }
    $entry = ['text' => $text, 'value' => $value, 'state' => $state, 'dates' => $read('.//time'.$seen.'/@datetime'), 'invoice' => preg_match('/(?:INV-|#)\w+/', $text, $m) ? $m[0] : null,
        'links' => $read('descendant-or-self::a'.$seen.'/@href'), 'forms' => $read('.//form/@action'), 'opens' => $node->getAttribute('data-domains-opens') ?: null,
        'blocked' => $x->query('descendant-or-self::*[@aria-disabled="true"]'.$seen, $node)->length > 0];
    expect($entry['opens'] === null ? $entry['forms'] === [] : $x->query('.//a[@href]'.$seen.'|.//button[not(@disabled) and not(@aria-disabled="true")]'.$seen, $node)->length > 0, 'A row has the control it says it opens, and no form without one: '.$text);
    return $entry;
}
