<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/runner-entry.php';
// Registrations and renewals share one fixture start; each kind is its own reset case, and each seed is restored before its fault.
const STAFF_RELEASE_KINDS=['register','renew'];
require __DIR__.'/Support/staff-release-states.php';
