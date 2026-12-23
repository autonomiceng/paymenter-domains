<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Illuminate\Support\Str;
final class OwnerHelp
{
    // Stable help page anchors and the ## heading each one belongs to.
    public const ANCHORS=['nameservers'=>'Nameservers','glue-records'=>'Glue records','dns-records'=>'DNS records','dnssec'=>'DNSSEC','transfer-lock'=>'Transfer lock','transfer-code'=>'Auth code','privacy'=>'WHOIS privacy','contacts'=>'Contacts','auto-renew'=>'Auto-renew'];
    // The rows with a "?", where the name itself needs explaining, and the anchor that explains each one.
    public const SECTIONS=['ds'=>'dnssec','lock'=>'transfer-lock','auth_code_email'=>'transfer-code','privacy'=>'privacy'];
    // One short line per popover. The help page has the full text.
    public const SUMMARIES=[
        'dnssec'=>'Copy the DS record exactly as your DNS provider shows it.',
        'transfer-lock'=>'When it’s off, anyone with the auth code can move this domain.',
        'transfer-code'=>'Also called an EPP code. Treat it like a password.',
        'privacy'=>'Some registries require the owner’s details to stay public.',
    ];
    public static function path(): string
    {
        return dirname(__DIR__).'/resources/help/owner-help.md';
    }
    /** Keep the stored help section and anchor for future use, without advertising an unavailable feature. */
    public static function anchors(): array
    {
        return \Paymenter\Extensions\Servers\Domains\Presentation\PrivacyVisibility::SHOWN?self::ANCHORS:array_diff_key(self::ANCHORS,['privacy'=>true]);
    }
    /** The help page body: raw HTML escaped, unsafe links dropped, a stable id on each ## heading. */
    public static function html(?string $markdown=null): string
    {
        $markdown??=(string)file_get_contents(self::path());
        if (!\Paymenter\Extensions\Servers\Domains\Presentation\PrivacyVisibility::SHOWN) { $markdown=preg_replace('~^## WHOIS privacy\R.*?(?=^## |\z)~ms','',$markdown); }
        // Customers never see a registrar's name; the button's own label stands in for {nameservers}.
        $markdown=str_replace('{nameservers}',\Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::nameservers(),$markdown);
        $html=(string)Str::markdown($markdown,['html_input'=>'escape','allow_unsafe_links'=>false]);
        $ids=array_flip(self::ANCHORS);
        $html=preg_replace('~<h1>.*?</h1>\s*~s','',$html,1);
        return preg_replace_callback('~<h2>(.*?)</h2>~s',fn(array $m)=>isset($ids[html_entity_decode($m[1],ENT_QUOTES)])?'<h2 id="'.$ids[html_entity_decode($m[1],ENT_QUOTES)].'" class="domains-h2">'.$m[1].'</h2>':$m[0],$html);
    }
}
