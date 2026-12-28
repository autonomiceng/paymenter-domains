<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Concerns;

use App\Models\Server;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;

/** Only the tab that requested a price read follows it. The list can start reads on several accounts. */
trait FollowsPrices
{
    /** @var array<int,array{started:int,failed:?int,slow?:bool,foreground?:bool}> One entry per account; failed is the last failure before this read. */
    #[Locked]
    public array $priceReads = [];

    abstract protected function refreshPrices(): void;

    protected function poll(): ?array
    {
        if (!$this->priceReads) { return null; }
        foreach ($this->priceReads as $read) {
            if (empty($read['foreground'])) { return ['pollPrices', 5, true]; }
        }
        return ['pollPrices', 60];
    }

    public function pollPrices(): void
    {
        Staff::requireView();
        // Never advance an open form's review stamp under the person editing it.
        if (!$this->priceReads || $this->mountedActions) { $this->skipRender(); return; }
        if (!Staff::can(Staff::POLICY) || !Staff::can(StaffSettingsReview::permission('import'))) {
            $this->priceReads = [];
            return;
        }
        $now = app(Clock::class)->now()->getTimestamp();
        $before = $this->poll();
        $finished = false;
        foreach ($this->priceReads as $server => $read) {
            try { $progress = StaffCatalogue::routed()?->progress($server); }
            catch (\DomainException|\Illuminate\Database\Eloquent\ModelNotFoundException) { $progress = null; }
            $state = $progress['state'] ?? 'idle';
            // A second click inside the account's one-minute limit can still say Ready
            // for the previous feed. Follow the new read and all of its local saves.
            // A read booked for later still shows the failure before it, until its own turn.
            $booked = $state === 'retrying' && isset($progress['due_at']) && ($progress['failed_at'] ?? null) === $read['failed'];
            if ($booked || in_array($state, ['running', 'queued'], true) || ($state === 'ready' && !empty($progress['interactive']))) {
                if (empty($read['slow']) && $now >= $read['started'] + 120) {
                    Notification::make()->warning()->title('Price sync is taking longer than usual')->body(Server::find($server)?->name)->send();
                    $this->priceReads[$server]['slow'] = true;
                }
                if ($now >= $read['started'] + 900) { $this->priceReads[$server]['foreground'] = true; }
                continue;
            }
            unset($this->priceReads[$server]);
            $finished = true;
            $name = Server::find($server)?->name;
            $notice = Notification::make()->body($name);
            if ($state === 'ready' && isset($progress['succeeded_at'])) { $notice->success()->title('Prices updated'); }
            else { $notice->warning()->title('Prices not updated'); }
            $notice->send();
        }
        if ($finished) { $this->refreshPrices(); }
        elseif ($this->poll() === $before) { $this->skipRender(); }
    }
}
