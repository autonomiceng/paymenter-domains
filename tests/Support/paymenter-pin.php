<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
/** The pinned Paymenter release, as KEY => value from paymenter.version; scripts/paymenter_pin.py names the keys. */
function paymenterPin(): array
{
    return parse_ini_file(dirname(__DIR__, 2).'/paymenter.version', false, INI_SCANNER_RAW)
        ?: throw new RuntimeException('paymenter.version at the repository root is missing or unreadable.');
}
