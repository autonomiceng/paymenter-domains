<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Concerns;

use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;

/** Only the tab that requested a price read follows it. The list can start reads on several accounts. */
trait FollowsPrices
{
    /** @var array<int,array{started:int,slow?:bool}> One entry per account. */
    #[Locked]
    public array $priceReads = [];

    abstract protected function refreshPrices(): void;

    protected function poll(): ?array
    {
        if (!$this->priceReads) { return null; }
        $age = app(Clock::class)->now()->getTimestamp() - max(array_column($this->priceReads, 'started'));
        return $age >= 900 ? ['pollPrices', 60] : ['pollPrices', 5, true];
    }

    public function pollPrices(): void
    {
        Staff::requireView();
        // Never advance an open form's review stamp under the person editing it.
        if (!$this->priceReads || $this->mountedActions) { $this->skipRender(); return; }
        if (!Staff::can(Staff::POLICY) || !Staff::can(\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::permission('import'))) {
            $this->priceReads = [];
            return;
        }
        $now = app(Clock::class)->now()->getTimestamp();
        $finished = false;
        foreach ($this->priceReads as $server => $read) {
            try { $progress = StaffCatalogue::routed()?->progress($server); }
            catch (\DomainException|\Illuminate\Database\Eloquent\ModelNotFoundException) { $progress = null; }
            $state = $progress['state'] ?? 'idle';
            // A second click inside the account's one-minute limit can still say Ready
            // for the previous feed. Follow the new read and all of its local saves.
            if (in_array($state, ['running', 'queued'], true) || ($state === 'ready' && !empty($progress['interactive']))) {
                if (empty($read['slow']) && $now >= $read['started'] + 120) {
                    Notification::make()->warning()->title('Price sync is taking longer than usual')->send();
                    $this->priceReads[$server]['slow'] = true;
                }
                continue;
            }
            unset($this->priceReads[$server]);
            $finished = true;
            $name = \App\Models\Server::find($server)?->name;
            $notice = Notification::make()->body($name);
            if ($state === 'ready' && isset($progress['succeeded_at'])) { $notice->success()->title('Prices updated'); }
            else { $notice->warning()->title('Prices not updated'); }
            $notice->send();
        }
        if ($finished) { $this->refreshPrices(); }
        elseif ($this->poll()[1] === 5) { $this->skipRender(); }
    }
}
