{{-- A refusal for want of a glue record links its fix, the editor at $glue. --}}
@php([$before, $add, $after] = preg_split('/(Add glue records)/', $errors->first('nameservers'), 2, PREG_SPLIT_DELIM_CAPTURE) + [1 => null, 2 => ''])
@if ($add && isset($glue))<p id="{{ $id }}-error" class="domains-error">{{ $before }}<a class="domains-a" data-dialog-open href="{{ $glue }}">{{ $add }}</a>{{ $after }}</p>
@else <p id="{{ $id }}-error" class="domains-error">@include('domains::partials.ticket-text', ['text' => $errors->first('nameservers')])</p>@endif
