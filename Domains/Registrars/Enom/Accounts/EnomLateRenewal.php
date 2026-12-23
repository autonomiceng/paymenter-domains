<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
/** The site rule allows late renewal; the account's own proof decides. Live requires dated provider evidence in the deployment, never prefilled lifecycle settings. */
final class EnomLateRenewal
{
    public const PAUSED='late_renewal_paused';
    public const CONTRACT='enom_grace_v1';
    public const HELP='Renews expired domains for one year after fresh registrar checks. The invoice uses the current cost plus the regular margin. Auto Pay follows the domain’s settings and tries once. Redemption needs support.';
    public static function available(AccountBinding $b): bool
    {
        if(!EnomTestRenewal::accepted($b)){return false;}
        if($b->environment===Environment::Test){return true;}
        try{
            $e=EnomLive::account($b)['late_renewal_evidence']??null;
            return is_array($e)&&($e['contract']??null)===self::CONTRACT
                &&is_string($e['reference']??null)&&trim($e['reference'])!==''&&strlen($e['reference'])<=255
                &&is_string($e['sha256']??null)&&preg_match('/^[a-f0-9]{64}$/D',$e['sha256'])===1
                &&is_string($e['verified_at']??null)&&preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D',$e['verified_at'])
                &&($at=\DateTimeImmutable::createFromFormat(DATE_ATOM,$e['verified_at']))!==false&&$at->format(DATE_ATOM)===$e['verified_at']&&$at<=app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()
                &&($e['expiry_timezone']??null)==='America/Los_Angeles'
                &&($e['deadline']??null)==='expiry_plus_delete_day'
                &&($e['price']??null)==='getextendinfo_check_renewal';
        }catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
    }
    public static function accepted(AccountBinding $b): bool
    {return SiteRules::on('late_renewal')&&self::available($b);}
}
