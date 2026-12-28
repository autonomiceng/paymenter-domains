{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
<form wire:submit="save" class="domains-editor domains-editor-{{ $editor->kind }}">
    @if ($editor->unreadable)
        <p>{{ $reason }}</p>
        @if ($srv)<a href="{{ $srv }}" class="fi-link domains-link domains-srv-link">Edit SRV records</a>@endif
    @else
        <div class="domains-editor-fields">
            @if ($editor->kind !== 'contacts' && !empty($editor->data['records']))
                <div class="domains-record-head" aria-hidden="true"><span>Type</span><span>Name</span><span>Value</span></div>
            @endif
            {{ $editor->form }}
            @if ($srv)<a href="{{ $srv }}" class="fi-link domains-link domains-srv-link">Edit SRV records</a>@endif
        </div>
        @if ($editor->kind !== 'contacts')
            <p class="domains-sub domains-editor-warning">{{ $reason }}</p>
        @endif
    @endif
    <x-filament::actions class="domains-form-end">
        @unless ($editor->unreadable)<x-filament::button type="submit" wire:target="save">Save</x-filament::button>@endunless
        <x-filament::button tag="a" :href="$back" color="gray">Cancel</x-filament::button>
    </x-filament::actions>
</form>
