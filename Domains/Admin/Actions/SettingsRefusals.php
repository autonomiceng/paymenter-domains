<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRule};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget, IdentityRefused, LiveActivation};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{CatalogueImportFailure, TldFacts, TldRegistrar};
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Filament\Notifications\Notification;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts, SiteRules, StaffSettingsWrites};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestCallLimit, EnomTestSendLimit};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, RegistrarFactories};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadDeferred, SandboxEnrollment};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** Staff words for a refused settings change: what stopped it, whether anything was sent or saved, and what to do next. */
final class SettingsRefusals
{
    private const OUTCOME_NEXT='Open the account page to check before you try again; trying again may send another key check.';
    public const SAVED_OUTCOME_UNKNOWN='NameSilo accepted the key, but we can’t tell if the account saved. '.self::OUTCOME_NEXT;
    public const GENERIC_OUTCOME_UNKNOWN='We can’t tell if a key check was sent or if the account saved. '.self::OUTCOME_NEXT;
    private const NO_KEY_CHECK='No key check was sent and nothing was saved.';
    private const NOT_SENT='Nothing was sent to the registrar.';
    /** Says what stopped the send. Only over_limit, or no finer reason, is about the count. */
    private static function testRefusal(EnomTestCallLimit $error,string $name,int $server,array $data): string
    {
        $earlier=$name==='import'?'Earlier reads in this sync may have been sent and counted. ':'';
        return match($error->reason){
            'send_guard'=>'This site does not allow that Enom request, so it was not sent. '.$earlier.'Add it to the send guard list to allow it.',
            'bad_setting'=>'Our test send limit setting is missing or not valid, so this Enom request was not sent. '.$earlier,
            'unreadable'=>'We could not read our test send count, so this Enom request was not sent. '.$earlier.'Try again in a minute.',
            default=>'Our test send check stopped this Enom request before sending. '.$earlier.EnomTestSendLimit::facts(($account=Account::where('server_id',$server)->first())?EnomTestSendLimit::login($account):($data['uid']??null))};
    }
    private static function registrarName(array $data): string { return Accounts::NAMES[$data['registrar']??'']??'The registrar'; }
    /** Only our own rules refuse a change. Any other error means it couldn't be saved. */
    public static function refused(\Throwable $error,string $name,array $data,int $server,?int $tld): Notification
    { return Notification::make()->danger()->title(match(true){$name==='probe'=>$error->getMessage()===StaffSettingsWrites::NOT_VERIFIED?'Couldn’t verify balance':'Connection test failed',in_array($error->getMessage(),[AccountBindings::KEY_ELSEWHERE,AccountBindings::KEY_UNANSWERED],true)=>self::KEY_NOT_SAVED,$error instanceof \DomainException=>'Change refused',default=>"Couldn't save"})->body(self::refusal($error,$name,$data,$server,$tld)); }
    /** A refused NameSilo key says so in its title, and its sentence says why. */
    public const KEY_NOT_SAVED='Key not saved';
    /** Staff text for a refused settings change; never echoes unrecognized exception text. */
    public static function refusal(\Throwable $error,string $name,array $data=[],int $server=0,?int $tld=null): string
    {
        if($error instanceof LoginRefused){
            $registrar=(string)Account::where('server_id',$server)->value('registrar_key');
            [$reason,$step]=RegistrarFacts::refusedLogin($registrar,AccountReadBudget::loginRefused($server));
            return $step!==null?$reason.' '.$step:($name==='probe'?TldFacts::registrar($registrar).' rejected the login. Check the API credentials and try again.':$reason);
        }
        if($name==='seller'&&($message=TldRegistrar::refusal($error,$data,$tld))!==null){return $message;}
        if($name==='tld_settings'&&$error instanceof \DomainException&&($text=SettingsActions::termsRefusal($error->getMessage(),$data,$server,$tld))!==null){return $text;}
        if($name==='acceptance'&&$error->getMessage()===Audit::TOO_LARGE){return 'That is too many changes for one save. Save fewer at a time. Nothing was saved.';}
        if($error instanceof EnomTestCallLimit&&(Account::where('server_id',$server)->value('environment')??($data['environment']??null))==='live'){return 'We stopped this before it reached Enom. Earlier reads may have been sent. Check API calls on the account page.';}
        return $error instanceof EnomTestCallLimit?self::testRefusal($error,$name,$server,$data)
                :match($error->getMessage()){\Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation::MESSAGE=>\Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation::STAFF,PricingRule::TOO_LARGE=>'This makes a price too large to save. Lower the markup or the card fee. Nothing was changed.',StaffSettingsWrites::PROCESSING_UNCHANGED=>'Registrar requests are already set that way.',
                AccountBindings::KEY_ELSEWHERE,AccountBindings::KEY_UNANSWERED,LiveActivation::LIMITS,LiveActivation::UNLISTED=>$error->getMessage(),
                CardFee::INVALID=>'Enter a card fee from 0% to 99.99% and a fixed amount from $0 to $100,000, with up to two decimal places. Nothing was changed.',
                \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands::NO_SELLER=>'No registrar takes its new orders yet, so Sell would do nothing. Use Start selling on its TLD page to choose one. Nothing was saved.',
                \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands::OTHER_SELLER=>'Another registrar account takes its new orders, so Sell here would do nothing. Use Change registrar on its TLD page to move it. Nothing was saved.',
                // The TLDs for sale list has already refreshed itself.
                Review::CHANGED=>match($name){'enroll_sandbox'=>'This expired, or someone else changed this account. '.self::NO_KEY_CHECK.' Try again.','acceptance'=>'Review the refreshed list and try again.',default=>($name==='probe'?'':'Nothing was saved. ').'Reload the page and try again.'},
                Review::STAFF_REQUIRED=>$name==='enroll_sandbox'?'Your permissions changed. '.self::NO_KEY_CHECK:'Your permissions changed. Nothing was saved.',
                StaffSettingsWrites::WORKERS_REQUIRED=>($account=Account::where('server_id',$server)->first())?StaffSettingsWrites::processingBlocker($account)??'Setup changed. Reload the page and try again.':'This registrar account was removed. Choose another registrar.',
                RegistrarFactories::TEST_CATALOGUE_OFF=>'Sync prices is off for this account on this site. '.self::NOT_SENT,
                CatalogueImportFailure::MESSAGE=>'Sync did not finish. Check saved prices and what is for sale. Some registrar reads may have been sent. Check TLDs & pricing, then try again.'
                    .($error instanceof \Paymenter\Extensions\Servers\Domains\Catalogue\Staff\CatalogueImportFailure?' '.TldFacts::syncCause($error->failureCode).'.':''),
                StaffSettingsWrites::CHECKS_OFF=>'Connection checks are off on this site. '.self::NOT_SENT,
                IdentityRefused::CREDENTIALS_REFUSED=>'Enom refused the user ID or API token. Check both for this account type.',
                IdentityRefused::UNAVAILABLE=>'Enom did not confirm this account. Nothing was saved. Try again later.',
                \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator::UNCONFIRMED=>'Registrar key could not be confirmed. Nothing was saved. Check the API details and try again.',
                \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator::UNANSWERED=>self::registrarName($data)." didn't answer. Nothing was saved. Try again in a few minutes.",
                \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator::REFUSED=>self::registrarName($data).' refused this API key. Nothing was saved. Check the key, its account type and any IP limit set on it.',
                StaffSettingsWrites::NOT_VERIFIED=>($known=Accounts::displayName((string)Account::where('server_id',$server)->value('registrar_key')))===null?'The registrar didn’t confirm the balance. Reload the account list.':$known.' didn’t confirm the balance. Try again later.',
                IdentityRefused::ENVIRONMENT_REFUSED=>'Enom reads for this account type are off on this site. '.self::NOT_SENT,
                IdentityRefused::ACCOUNT_CHANGED=>'These credentials belong to a different account. The saved account was kept.',
                StaffSettingsWrites::SANDBOX_CONFIRM=>'Tick the box to continue. '.self::NO_KEY_CHECK,
                AccountBindings::SANDBOX_MISMATCH=>'This doesn’t match the selected account. '.self::NO_KEY_CHECK.' Try again.',
                Review::REGISTRAR_OFF,AccountBindings::SERVER_OFF=>$name==='enroll_sandbox'?'This registrar account is off or missing. '.self::NO_KEY_CHECK.' Turn it on in Servers, then try again.':'This registrar account is off or missing. Turn it on in Servers, then try again.',
                StaffReason::REQUIRED=>$name==='enroll_sandbox'?StaffReason::REQUIRED.' '.self::NO_KEY_CHECK:StaffReason::REQUIRED.' Nothing was changed.',
                AccountBindings::KEY_ENROLLED=>'This test key is already on another registrar account. Each key can be used once. Keep using that account, or use a different key on a new registrar account. '.self::NOT_SENT,
                AccountBindings::ENROLLMENT_UNREADABLE=>'Another test account’s saved details can’t be read, so we can’t check this key. Restore those details, then try again. '.self::NOT_SENT,
                SandboxEnrollment::UNAVAILABLE=>'NameSilo test accounts are off on this site, and live NameSilo accounts can’t be connected. '.self::NOT_SENT,
                AccountBindings::ENROLLMENT_FIXED=>'This older test enrollment cannot rotate its key. Connect a new registrar account to use a different key. '.self::NOT_SENT,
                \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::FRESH_SERVER=>'This registrar account already has saved settings, records or domains. Use a new registrar account. '.self::NO_KEY_CHECK,
                SandboxEnrollment::INVALID_INPUT=>'Check the label and key. The label must be one line of up to 128 bytes with no spaces at the start or end, and can’t contain the key. The key can be up to 256 characters, with no spaces or control characters. '.self::NOT_SENT,
                \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator::SANDBOX_CHECK_FAILED=>'Nothing was saved. NameSilo did not confirm the key. It may be wrong, or the reply may be missing or unclear. Check the key and try again. Trying again may send another key check.',
                AccountBindings::ENROLLMENT_UNSAVED=>self::SAVED_OUTCOME_UNKNOWN,
                IdentityRefused::NAMESILO_UNAVAILABLE=>'NameSilo did not confirm the key. Check the API key and account mode. Nothing was saved.',
                Review::KEY_USED=>$name==='enroll_sandbox'?'This was already submitted, so no new key check was sent. An earlier try may still be running, and this page can’t show that. Wait for it to finish. '.self::OUTCOME_NEXT:'This was already submitted. Check this page, then try again if you need to.',
                CardFee::UNCOVERABLE=>'No price can cover the card fee with this markup. Lower the markup or the card fee. Nothing was changed.',
                BillingCalendar::INVALID_TIMING=>'Enter whole numbers of days. Nothing was saved.',
                BillingCalendar::INVALID=>'Issue days must be more than due days. Issue days can be at most 365 and due days at least '.BillingCalendar::MIN_DUE.'. Nothing was saved.',
                default=>match(true){$name==='probe'&&$error instanceof ReadDeferred=>'We’ve reached our API call limit. Try again later.',default=>match($name){'enroll_sandbox'=>self::GENERIC_OUTCOME_UNKNOWN,'seller'=>'The registrar change could not be saved. Reopen Change registrar and try again.',default=>!$error instanceof \DomainException?UnexpectedError::STAFF:(isset(SiteRules::CHOICES[$name])?$error->getMessage():'Check this page, then try again. If it fails again, open System checks on the registrar account.')}}};
    }
}
