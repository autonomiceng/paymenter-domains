<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
/** A value the page expects but does not have. One word for customers and staff, never a pill. Danger text with the red
 * hexagon when the reader must act, with its one fix or a cause that names the step. When nothing is needed, the word
 * goes muted with no icon, so word and tone cannot disagree.
 * Values that do not apply are hidden, not Missing; "Off" is a value. */
final class Missing
{
    /** Cause for a price or offer a customer needs before buying. */
    public const ASK_FIRST = 'Contact support before you buy';
    public const LABEL = 'Missing';
    /** A registrar value we have not read yet, and no read has failed: neutral, for customers and staff alike. Missing (red) is kept for a failed read. */
    public const NOT_READ = 'Not read';
    /** The staff err mark in the row size, its cross cut out so it sits on any surface. */
    public const ICON = '<svg class="domains-missing-mark" width="14" height="16" viewBox="0 0 16 18" fill="currentColor" fill-rule="evenodd" aria-hidden="true"><path d="M8 .3l7.7 4.3v8.8L8 17.7.3 13.4V4.6zM8 7.8l2.4-2.4 1.2 1.2L9.2 9l2.4 2.4-1.2 1.2L8 10.2l-2.4 2.4-1.2-1.2L6.8 9 4.4 6.6l1.2-1.2z"/></svg>';
    public const COLOR = 'danger';
    public const FILLS = 'Fills in by itself';
    /** Causes for a value nobody has to act on, besides a fill-in. */
    public const NO_TIME = 'No time recorded.';
    public const NO_INVOICE = 'No invoice linked.';
    public const NO_PAID_INVOICE = 'No paid invoice recorded.';
    private const CALM = [self::NO_TIME, self::NO_INVOICE, self::NO_PAID_INVOICE];
    public static function is(mixed $value): bool { return $value === null || $value === '' || $value === []; }
    /** A cause for a value nobody has to act on: "Fills in by itself" and when. */
    public static function fills(string $when): string { return self::FILLS.' '.$when; }
    public static function needsNothing(?string $cause): bool
    { return $cause !== null && (str_starts_with($cause, self::FILLS) || in_array($cause, self::CALM, true)); }
    public static function color(?string $cause = null): string { return self::needsNothing($cause) ? 'gray' : self::COLOR; }
    public static function icon(?string $cause = null): ?HtmlString { return self::needsNothing($cause) ? null : new HtmlString(self::ICON); }
    /** The ticket form, or null while tickets are off. */
    public static function ticketUrl(): ?string
    { return !config('settings.tickets_disabled', false) && Route::has('tickets.create') ? route('tickets.create') : null; }
    /** Where "Contact support" goes: the ticket form, else config `domains.support_url` (an http:, https:, mailto: or tel: link with a real destination), else nowhere, and System checks tells staff. */
    public static function supportUrl(): ?string
    {
        if (($ticket = self::ticketUrl()) !== null) { return $ticket; }
        $url = trim((string) config('domains.support_url'));
        $web = in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
        $usable = $web ? (string) parse_url($url, PHP_URL_HOST) !== '' : preg_match('#^(mailto:[^@\s]+@[^@\s]|tel:\+?[0-9])#i', $url) === 1;
        return $usable ? $url : null;
    }
    /** The fix when only people can help. With no way to reach us set up, the step still shows as plain words. */
    public static function support(?string $url): array { return ['label' => 'Contact support', 'url' => $url]; }
    /** The same link, named for the ticket form when that is what it opens. */
    public static function ticket(?string $url): ?array
    { return $url === null ? null : ['label' => config('settings.tickets_disabled', false) ? 'Contact support' : 'Open a ticket', 'url' => $url]; }
    /** Client markup. $fix is ['label' => ..., 'url' => ...] or markup such as a button form. */
    public static function html(?string $cause = null, array|Htmlable|null $fix = null): HtmlString
    {
        return new HtmlString(view('domains::partials.missing', ['cause' => $cause, 'fix' => $fix])->render());
    }
}
