<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

use Paymenter\Extensions\Servers\Domains\Data\RequestContext;

/** A failed registrar read with its one fixed cause, never provider text or ids. HoldingReadRetry::reason gives its staff line. */
final class ReadFailed extends \DomainException
{
    /** Our daily call cap refused before sending, a registrar reply code, no reply, a reply that could not be read, or a glue list that leaves out a host's name. */
    public const CAUSE='/^(?:call_cap_reached:[1-9][0-9]{0,8}|reply_code:[1-9][0-9]{0,5}|transport_unavailable|response_unavailable|glue_host_unnamed)$/D';
    public readonly ?string $cause;
    /** $account: the registrar refused the account itself, so every other read would get the same reply. */
    public function __construct(?string $cause=null,public readonly bool $account=false)
    {
        parent::__construct(RequestContext::READ_FAILED);
        $this->cause=$cause!==null&&preg_match(self::CAUSE,$cause)?$cause:null;
    }
}
