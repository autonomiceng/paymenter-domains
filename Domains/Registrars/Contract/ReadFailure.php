<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Data\RequestContext;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\CatalogueImportFailure;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, HoldingObservationWork};
/** Closed read diagnostics. Exception messages, account secrets and provider bodies are never stored. */
final class ReadFailure
{
    public const CODES=['domain_not_in_account','read_failed','read_exception','read_deadline','read_no_evidence','read_identity_changed',
        'account_unavailable','binding_mismatch','configuration_unverified','encryption_unavailable','storage_unavailable',
        'catalogue_reader_unavailable','catalogue_acceptance_unavailable','catalogue_acceptance_changed',
        'catalogue_call_capacity','catalogue_evidence_missing','catalogue_evidence_invalid','catalogue_import_failed','catalogue_interrupted'];
    public static function safe(mixed $code): string
    { return in_array($code,self::CODES,true)?$code:'read_exception'; }
    /** Saves why one record family stays unread; its answer says nothing about the others. False when the next read would fail the same way:
     * no connection, a refused account, a used up call cap or deadline, or lost authority. A used up request budget refuses the next read itself. */
    public static function family(array &$out,string $family,\Throwable $error): bool
    {
        if ($error instanceof ReadRefusal) { throw $error; }
        // CAA records stay unread until they are gone, so another family's failure, which can be read again, explains the hold.
        if (!isset($out['failure_code'])||isset($out['dns']['caa'])&&$out['failed_family']==='dns') {
            $out=[...$out,'failure_code'=>self::code($error),'failure_detail'=>self::detail($error),'failed_family'=>$family];
        }
        $answered=!$error instanceof \PDOException&&in_array(self::code($error),['read_failed','read_exception'],true)
            &&!($error instanceof ReadFailed&&$error->account)&&!preg_match('/^(?:transport_unavailable|call_cap_reached)/',self::detail($error)??'');
        if (!$answered) { $out['read_ended']=true; }
        return $answered;
    }
    /** A failed read's fixed cause (ReadFailed), or for an unexpected read error its class and where our code or a library threw it, never its message. */
    public static function detail(\Throwable $error): ?string
    {
        if ($error instanceof ReadFailed) { return $error->cause; }
        $code=self::code($error);
        if ($code==='read_failed') { return match ($error->getMessage()) { ManagementProtocol::TRANSPORT_UNAVAILABLE=>'transport_unavailable', ManagementProtocol::RESPONSE_UNAVAILABLE=>'response_unavailable', default=>null }; }
        if ($code!=='read_exception') { return null; }
        $class=new \ReflectionClass($error);
        // An anonymous error class is named by the class it extends.
        return ($class->isAnonymous()?$class->getParentClass():$class)->getShortName().' at '.basename($error->getFile()).':'.$error->getLine();
    }
    public static function code(\Throwable $error, string $fallback='read_exception'): string
    {
        if ($error instanceof CatalogueImportFailure) { return $error->failureCode; }
        if ($error instanceof \Illuminate\Contracts\Encryption\DecryptException) { return 'encryption_unavailable'; }
        if ($error instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) { return 'account_unavailable'; }
        if ($error instanceof \Illuminate\Database\QueryException) { return 'storage_unavailable'; }
        if ($error instanceof \Paymenter\Extensions\Servers\Domains\Data\AccountBindingMismatch) { return 'binding_mismatch'; }
        if ($error instanceof \Paymenter\Extensions\Servers\Domains\Registrars\Contract\DomainNotInAccount) { return 'domain_not_in_account'; }
        // Match only known local messages; arbitrary exception text cannot become a diagnostic code.
        return match ($error->getMessage()) {
            RequestContext::READ_FAILED, ManagementProtocol::TRANSPORT_UNAVAILABLE, ManagementProtocol::RESPONSE_UNAVAILABLE=>'read_failed',
            RequestContext::DEADLINE_REACHED, DomainObservation::DEADLINE_REACHED=>'read_deadline',
            DomainObservation::UNAVAILABLE=>'read_no_evidence', DomainObservation::NAME_CHANGED=>'read_identity_changed',
            AccountBindings::SERVER_OFF, AccountBindings::CATALOGUE_ACCOUNT_OFF=>'account_unavailable',
            AccountBindings::BINDING_MISMATCH, HoldingObservationWork::QUEUE_BINDING_CHANGED=>'binding_mismatch',
            AccountBindings::CONFIGURATION_UNVERIFIED=>'configuration_unverified',
            RegistrarRegistry::READER_UNAVAILABLE, RegistrarRegistry::READER_INVALID=>'catalogue_reader_unavailable',
            default=>in_array($fallback,self::CODES,true)?$fallback:'read_exception',
        };
    }
}
