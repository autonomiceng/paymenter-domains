<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

/** What happened and the fix, printed as one line. */
final class TestRefused extends \RuntimeException
{
    public function __construct(string $what, string $fix)
    { parent::__construct('Refused: '.$what.'. Fix: '.$fix.'.'); }
}
