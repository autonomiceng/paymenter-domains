<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;

use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Admin\Support\HelpHint;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{CallConsumer, CallLimits, Profiles, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;

/** The fields of Edit call limits. Every account has a search share; the other two are for a registrar whose limits staff set. */
final class CallLimitFields
{
    /** @param ?string $at The field the dialog opens at, when it isn't the first. @return list<TextInput|TextEntry> */
    public static function make(Account $account, ?string $at): array
    {
        $server = (int) $account->server_id;
        $editable = Profiles::of($account->registrar_key)?->editableCallLimits ?? false;
        $limits = $editable ? RegistrarRegistry::callLimits($account) : null;
        // The texts follow the fields as staff type. $used is what this account has called so far, or null when that can't be read.
        $texts = static function ($get) use ($account, $server, $editable): array {
            $usage = RegistrarFacts::usage($account);
            $day = $editable ? self::whole($get('day')) : self::whole($usage['limit'] ?? null);
            return self::texts($day, CallLimits::share($get('search')), CallLimits::search($server), $usage);
        };
        // Filament casts numeric fields to floats after validating integer input.
        $field = static fn (string $name, string $label, \Closure|int|null $value, int $max): TextInput => TextInput::make($name)->label($label)->default($value)
            ->required()->integer()->minValue(1)->maxValue($max)->dehydrateStateUsing(static fn ($state): int => (int) $state)->autofocus($at === $name);
        $search = $field('search', 'Domain search', static fn (): int => CallLimits::search($server), CallLimits::SEARCH_MAX)
            ->suffix('% of daily calls')->live(debounce: 350)->helperText(static fn ($get): HtmlString => $texts($get)['search']);
        if (!$editable) {
            $day = self::whole(RegistrarFacts::usage($account)['limit'] ?? null);
            return [TextEntry::make('site_day')->label('Daily call limit')->state(($day === null ? '' : number_format($day).'. ').'Set in the server config.'), $search];
        }
        return [
            $field('day', 'Daily call limit', $limits['day'] ?? null, RegistrarRegistry::CALL_LIMIT_MAX)->live(debounce: 350)
                ->helperText(static fn ($get): ?HtmlString => $texts($get)['day']),
            $search,
            $field('minute', 'Calls per minute', $limits['minute'] ?? null, RegistrarRegistry::CALL_LIMIT_MAX)
                ->hintAction(HelpHint::make('Higher lets more visitors search at once.')),
        ];
    }

    private static function whole(mixed $value): ?int
    { return ($whole = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false ? null : $whole; }

    /** What the entered values would do now. Search's text has at most two parts: where it pauses, then what that costs, or else the ceiling.
     * @return array{day:?HtmlString,search:HtmlString} */
    private static function texts(?int $day, ?int $share, int $saved, ?array $usage): array
    {
        $used = $usage['used'] ?? null; $resets = ($usage['resets'] ?? null) === null ? '' : ' '.$usage['resets'].'.';
        $dayLine = $usage === null ? null : ($day !== null && $used >= $day
            ? RegistrarFacts::warn(number_format($used).' used, so every call stops, orders too.'.$resets)
            : new HtmlString(e(number_format($used).' used.'.$resets)));
        $lines = []; $cost = null;
        if ($day !== null && $share !== null) {
            $stops = CallLimits::searchStops($day, 0, $share);
            $line = 'Pauses at '.number_format($stops).' of '.number_format($day).' calls.';
            if ($used !== null && $used < $day) {
                $paused = $used >= CallLimits::searchStops((int) $usage['limit'], 0, $saved);
                if ($used >= $stops) { $line = RegistrarFacts::warn($line.' Still paused with '.number_format($used).' used.'); }
                elseif ($paused) { $line .= ' That allows '.number_format($stops - $used).' more until the reset.'; }
            }
            $lines[] = $line;
            // The parts that stop before search does on a day with this much of it.
            $given = array_filter(['price updates' => CallConsumer::Catalogue, 'domain refreshes' => CallConsumer::Holding],
                static fn (CallConsumer $other): bool => $other->limit($day, static fn (): int => $share) < $stops);
            if ($given !== []) { $cost = RegistrarFacts::warn('On a busy search day, '.implode(' and ', array_keys($given)).' wait for the reset.'); }
        }
        $lines[] = $cost ?? 'Up to '.CallLimits::SEARCH_MAX.'%, so checkout, renewals and paid orders keep the rest.';
        return ['day' => $dayLine, 'search' => new HtmlString(implode('<br>', array_map(static fn ($line): string => $line instanceof HtmlString ? $line->toHtml() : e($line), $lines)))];
    }
}
