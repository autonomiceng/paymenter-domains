<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Pages;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Panel;
use Paymenter\Extensions\Servers\Domains\Admin\Support\RegistrarPage;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Head;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\HistoryPage;
use Paymenter\Extensions\Servers\Domains\Presentation\AccountStatus;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
/** The History tab of a registrar account: its settings and price changes, newest first. */
class RegistrarHistory extends HistoryPage
{
    use RegistrarPage { head as private accountHead; }
    protected static ?string $slug = 'registrar-account-history';
    protected static bool $shouldRegisterNavigation = false;
    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;
    public static function canAccess(): bool { return Staff::can(Staff::POLICY); }
    public static function getRoutePath(Panel $panel): string { return '/registrar-account/{account}/history'; }
    /** The account's state once, with its reason right under it. Requests off says why only for the demo's own pause. */
    protected function head(): Head
    {
        $status = $this->status();$a = $this->record();
        $why = match ($status['label']) {
            AccountStatus::SET['connection_failed'][0], AccountStatus::SET['not_connected'][0],
            AccountStatus::SET['search_paused'][0], AccountStatus::SET['calls_paused'][0] => $status['reason'],
            AccountStatus::SET['orders_paused'][0] => $a !== null && DemoData::paused($a) ? $status['reason'] : null, default => null,
        };
        return $why === null ? $this->accountHead() : $this->accountHead()->detail(rtrim($why, '.').'.');
    }
    protected function events(): ?array { return TldFacts::accountHistory($this->account); }
}
