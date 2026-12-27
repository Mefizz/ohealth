<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <x-dialog-modal wire:model="showDispenses">
        <x-slot name="title">{{ __('medication-requests.dispenses') }}</x-slot>
        <x-slot name="content">
            <ul class="space-y-2">
                @foreach ($dispenses as $dispense)
                    <li class="flex justify-between gap-4" wire:key="medication-dispense-{{ $dispense['uuid'] }}">
                        <span>{{ $dispense['date'] }}</span>
                        <span>{{ $dispense['status'] }}</span>
                    </li>
                @endforeach
            </ul>
        </x-slot>
        <x-slot name="footer">
            <button type="button" class="button-minor" wire:click="$set('showDispenses', false)">
                {{ __('forms.close') }}
            </button>
        </x-slot>
    </x-dialog-modal>
</div>
