<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Illuminate\Support\Str;
final class OwnerHelp
{
    // Stable help page anchors and the ## heading each one belongs to.
    public const ANCHORS=['nameservers'=>'Nameservers','glue-records'=>'Glue records','dns-records'=>'DNS records','dnssec'=>'DNSSEC','transfer-lock'=>'Transfer lock','transfer-code'=>'Auth code','privacy'=>'WHOIS privacy','contacts'=>'Contacts','auto-renew'=>'Auto-renew'];
    // The rows with a "?" on the customer's page, and the heading that explains each one. Staff rows with the same subject say the same line (staff()).
    public const SECTIONS=['nameservers'=>'nameservers','dns'=>'dns-records','glue'=>'glue-records','auto-renew'=>'auto-renew','contacts'=>'contacts','privacy'=>'privacy','ds'=>'dnssec','lock'=>'transfer-lock','auth_code_email'=>'transfer-code'];
    // One short line per popover: what the setting is, and when you would touch it. The help page has the full text.
    public const SUMMARIES=[
        'nameservers'=>'Nameservers determine which DNS records your domain uses. Change them when switching providers.',
        'dns-records'=>'DNS records connect your domain to your website, email and other services. Only the provider marked “In use” answers for your domain.',
        'glue-records'=>'Glue records give the IP addresses of nameservers under your domain, like ns1.example.com.',
        'auto-renew'=>'We send a renewal invoice before expiry and renew your domain after payment.',
        'contacts'=>'The registrant is the person or organization the domain is registered to. Keep these details current.',
        'privacy'=>'WHOIS privacy hides contact details from public lookups where the registry allows it.',
        'dnssec'=>'DNSSEC helps verify DNS answers. Use the exact DS record from your DNS provider.',
        'transfer-lock'=>'Transfer lock blocks transfers to another registrar.',
        'transfer-code'=>'Your new registrar needs this code, also called an EPP code, to transfer your domain.',
    ];
    // Lines that are the whole answer: their popover has no Learn more.
    public const WHOLE=['glue-records','transfer-lock'];
    /** The line for a staff row, by the label staff read (DomainDecisions): the customer's own, or none for a row only staff have. */
    public static function staff(string $label): ?string
    {
        return self::SUMMARIES[['DS records'=>'dnssec','Email auth code'=>'transfer-code','Renewal'=>'auto-renew'][$label]??array_search($label,self::ANCHORS,true)]??null;
    }
    public static function path(): string
    {
        return dirname(__DIR__).'/resources/help/owner-help.md';
    }
    public static function anchors(): array
    {
        return self::ANCHORS;
    }
    /** The help page body: raw HTML escaped, unsafe links dropped, a stable id on each ## heading. */
    public static function html(?string $markdown=null): string
    {
        $markdown??=(string)file_get_contents(self::path());

        // Customers never see a registrar's name; the button's own label stands in for {nameservers}.
        $markdown=str_replace('{nameservers}',\Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::nameservers(),$markdown);
        $html=(string)Str::markdown($markdown,['html_input'=>'escape','allow_unsafe_links'=>false]);
        $ids=array_flip(self::ANCHORS);
        $html=preg_replace('~<h1>.*?</h1>\s*~s','',$html,1);
        return preg_replace_callback('~<h2>(.*?)</h2>~s',fn(array $m)=>isset($ids[html_entity_decode($m[1],ENT_QUOTES)])?'<h2 id="'.$ids[html_entity_decode($m[1],ENT_QUOTES)].'" class="domains-h2">'.$m[1].'</h2>':$m[0],$html);
    }
}
