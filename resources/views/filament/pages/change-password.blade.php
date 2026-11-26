<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6 max-w-xl">
        {{ $this->form }}

        <div>
            <x-filament::button type="submit" icon="heroicon-o-key">
                {{ __('admin.actions.save_password') }}
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
