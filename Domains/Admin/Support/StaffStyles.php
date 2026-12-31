<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Http\Response;
use Paymenter\Extensions\Servers\Domains\Presentation\DomainName;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
/** Layout Domains staff pages need on a plain Filament install, and the keyboard reveal of cut one-line text. Neutral
 * colours only, through a skin's tokens when it has them: the look belongs to a skin. */
final class StaffStyles
{
    public static function boot(): void
    {
        if (!defined(PanelsRenderHook::class.'::STYLES_AFTER') || !HookRegistration::claim(FilamentView::getFacadeRoot(), self::class)) { return; }
        FilamentView::registerRenderHook(PanelsRenderHook::STYLES_AFTER, static function (): string {
            $url = route('domains.assets.staff', ['version' => hash('sha256', self::css())], absolute: false);
            return '<link rel="stylesheet" href="'.e($url).'">';
        });
        FilamentView::registerRenderHook(PanelsRenderHook::BODY_END, static fn (): string => view('domains::partials.staff-reveal')->render());
    }

    public static function css(): string
    {
        return file_get_contents(dirname(__DIR__, 2).'/resources/css/staff.css').DomainName::styles();
    }

    public function asset(string $version): Response
    {
        $css = self::css();
        abort_unless($version === hash('sha256', $css), 404);

        return response($css, 200, [
            'Content-Type' => 'text/css; charset=UTF-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
