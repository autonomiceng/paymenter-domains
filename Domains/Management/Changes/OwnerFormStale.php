<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
/** What a form showed changed after it was opened, in another tab, by staff or at the registrar; nothing was requested. */
final class OwnerFormStale extends \DomainException
{
    public const MESSAGE = 'Your contact details changed after you opened this form, so nothing was saved. Open Edit to see the current details and try again.';
    public const REFUSAL='Opened details changed.', AGAIN='This changed after you opened it. Reload the page and try again.';
    public function __construct() { parent::__construct(self::REFUSAL); }
}
