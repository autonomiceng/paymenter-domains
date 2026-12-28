<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

/** Something only the server's owner can set, in the site's configuration. The page and a refused write say the same line: what is
 * missing and the setting that takes it. */
final class SiteSettingMissing extends \DomainException
{
    /** The setting that turns a registrar on for this site, as test or live. */
    public static function environmentKey(string $registrar): string
    { return $registrar === 'enom' ? 'domains.enom_identity.environment' : 'domains.namesilo_account.environment'; }

    /** No registrar is on for this site, so nothing can be connected. */
    public static function registrars(): self
    { return new self('Set '.self::environmentKey('enom').' or '.self::environmentKey('namesilo').' to test or live in the server config.'); }

    private static function list(string $registrar): string { return 'domains.'.$registrar.'_live.accounts in the server config.'; }

    /** The site's list has no row for this Live account. */
    public static function unlisted(string $registrar): self
    { return new self('Add this Live account ID and its daily limits to '.self::list($registrar)); }

    /** The row has no usable daily call or spend limit. */
    public static function limits(string $registrar): self
    { return new self('Set daily_call_cap and daily_spend_limit_usd for this account in '.self::list($registrar)); }

    /** The registrar's dated reply is missing or says nothing about what is asked. $about names the subject where no heading does. */
    public static function reply(string $registrar, string $name, ?string $about = null): self
    { return new self('Add '.$name.'’s dated reply'.($about === null ? '' : ' about '.$about).' to this account’s evidence in '.self::list($registrar)); }
}
