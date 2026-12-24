{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A domain's price with its years, wherever one stands: the total and its years, then the
     first year's saving and the later price. `lines` are TermChoice::lines() or a host's own totals in the same shape. With `select` and
     more than one line, the years are the control: a real select lies over its line, and the script shows the chosen term's line. Every
     word beside and under the price is written here. `data-long` marks a total too long for a theme's large price. --}}
@use('Paymenter\Extensions\Servers\Domains\Presentation\TermChoice')
@php
    $select ??= null;
    $first = $lines[1]['saving'] ?? null;
    $off = $first === null ? '' : trim(view('domains::storefront.saving', ['saving' => $first])->render()); // no space before a comma
    if (!$select || count($lines) < 2) { $lines = [$term => $lines[$term]]; }
    $menu = count($lines) > 1;
    $id ??= null;
@endphp
<div class="domains-years {{ $menu ? 'domains-years--menu' : '' }}">
    <div @if ($id) id="{{ $id }}" @endif>
        @foreach ($lines as $years => $line)
            <p class="domains-years__line" data-term-line="{{ $years }}" @if ($years !== $term) hidden @endif>
                <span class="domains-sr">Total</span>
                <strong @if ($years === $term) data-register-total @endif @if (mb_strlen($line['total']) > 7) data-long @endif>{{ $line['total'] }}</strong>
                <span class="domains-years__for">{{ $lead ?? 'for' }} {{ TermChoice::years($years) }}@if ($menu)<svg class="domains-years__more" viewBox="0 0 10 6" aria-hidden="true"><path d="m1 1 4 4 4-4" /></svg>@endif</span>
                @if ($first !== null || $line['then'] !== null)
                    {{-- "88% off first year, then $88.88 / year" is the longest line that fills the wide card's column. --}}
                    @php($named = $years > 1 && $first !== null && $line['then'] !== null)
                    <span @class(['domains-years__after', 'domains-years__after--fill' => $named && mb_strlen($line['then']) <= 13, 'domains-years__after--long' => $named && mb_strlen($line['then']) > 13])>@if ($first !== null)<span class="domains-years__first">{!! $off !!}{{ $years > 1 ? ' first year' : '' }}</span>{{ $line['then'] !== null ? ', ' : '' }}@endif
@include('domains::storefront.renewal', ['then' => $line['then']])</span>
                @endif
            </p>
        @endforeach
    </div>
    @if ($menu)
        <label class="domains-sr" for="{{ $select['id'] }}">Years for {{ $select['domain'] }}</label>
        <select id="{{ $select['id'] }}" name="term" form="{{ $select['form'] }}" @if ($id) aria-describedby="{{ $id }}" @endif data-register-term>
            @foreach ($lines as $years => $line)
                {{-- The commas read in a list the browser draws itself: "1 year, 80% off, $2.99". --}}
                <option value="{{ $years }}" @selected($years === $term) data-total="{{ $line['total'] }}" data-cents="{{ $line['cents'] }}"><span>{{ TermChoice::years($years) }}</span><i>, </i>@if ($line['saving'] !== null)@include('domains::storefront.saving', ['saving' => $line['saving']])<i>, </i>@endif<span class="domains-years__total">{{ $line['total'] }}</span></option>
            @endforeach
        </select>
    @endif
</div>
