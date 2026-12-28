{{-- MIT, Copyright (c) 2026 Autonomic Engineering. --}}
<form wire:submit="save" class="domains-editor domains-editor-{{ $editor->kind }}">
    @if ($srv)<div class="domains-space"><a href="{{ $srv }}" class="fi-link domains-link">Edit SRV records</a></div>@endif
    @if ($editor->unreadable)
        <p>{{ $reason }}</p>
    @else
        {{ $editor->form }}
        @if ($editor->kind !== 'contacts')
            <p class="domains-sub domains-editor-warning">{{ $reason }}</p>
        @endif
    @endif
    <x-filament::actions class="domains-form-end">
        @unless ($editor->unreadable)<x-filament::button type="submit" wire:target="save">Save</x-filament::button>@endunless
        <x-filament::button tag="a" :href="$back" color="gray">Cancel</x-filament::button>
    </x-filament::actions>
</form>
