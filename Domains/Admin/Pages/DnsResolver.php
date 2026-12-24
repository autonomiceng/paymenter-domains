<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Pages;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Head;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\SettingsPage;
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
/** Old address of the resolver page. The resolver is a row of Domains > Settings, so it only sends staff there. */
class DnsResolver extends SettingsPage
{
    protected static ?string $slug='dns-resolver';
    protected static bool $shouldRegisterNavigation=false;
    public static function canAccess(): bool {return Staff::can();}
    public function mount(): void {Staff::requireView();$this->redirect(DomainSettings::getUrl());}
    protected function head(): Head { return Head::make('Domains', Reader::Staff); }
    protected function sections(): array { return []; }
}
