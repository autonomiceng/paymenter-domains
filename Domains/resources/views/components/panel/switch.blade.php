{{-- MIT, Copyright (c) 2026 Autonomic Engineering. A setting row's switch (Panel\SettingsRow::toggle): the page's own action, drawn as a toggle. Blocked, it keeps focus, points to its reason and shows it on hover, focus or tap. It sits right before the word On or Off in the row's value. --}}
@php
    $click = $why === null && ! $action->isDisabled() ? $action->getLivewireClickHandler() : null;
    $colors = \Illuminate\Support\Arr::toCssClasses(\Filament\Support\get_component_color_classes(\Filament\Support\View\Components\ToggleComponent::class, $on ? 'primary' : 'gray'));
@endphp
<button type="button" role="switch" data-piece="switch" aria-checked="{{ $on ? 'true' : 'false' }}" aria-label="{{ $name }}"
    @if ($click) wire:click="{{ $click }}" wire:loading.attr="disabled" @elseif ($why !== null) aria-disabled="true" aria-describedby="{{ $why }}" @if ($reason ?? null) x-tooltip="{ content: @js($reason), theme: $store.theme }" @endif @else disabled @endif
    class="fi-toggle domains-panel-switch {{ $on ? 'fi-toggle-on' : 'fi-toggle-off' }} {{ $colors }}"><div><div aria-hidden="true"></div><div aria-hidden="true"></div></div></button>
