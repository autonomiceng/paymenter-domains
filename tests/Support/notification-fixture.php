<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Filament\Notifications\NotificationMailbox;

/** Direct callbacks and middleware-free Livewire tests publish unowned notifications. */
function fixtureNotifications(): array
{
    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();
    return $mailbox->pull();
}
