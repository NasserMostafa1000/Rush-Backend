<x-filament-panels::page>
    <form wire:submit="send" class="space-y-6">
        {{ $this->form }}

        <div class="flex justify-end">
            <x-filament::button type="submit" icon="heroicon-o-paper-airplane" color="primary">
                {{ __('admin.actions.send_notification') }}
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
