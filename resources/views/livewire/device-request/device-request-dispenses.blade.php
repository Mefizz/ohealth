<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <x-dialog-modal wire:model="showDispenses" maxWidth="3xl">
        <x-slot name="title">{{ __('device-requests.labels.dispenses') }}</x-slot>
        <x-slot name="content">
            <ul class="mb-6 space-y-2">
                @foreach ($dispenses as $dispense)
                    <li wire:key="device-dispense-{{ $dispense['uuid'] }}">
                        <button
                            type="button"
                            wire:click="showDetails('{{ $dispense['uuid'] }}')"
                            wire:loading.attr="disabled"
                            wire:target="showDetails"
                            class="button-minor flex w-full justify-between gap-4"
                        >
                            <span>{{ $dispense['date'] === null ? '-' : convertToAppDateFormat($dispense['date']) }}</span>
                            <span>{{ $dispense['status'] }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
            @if ($details !== [])
                <h3 class="mb-3 font-semibold">{{ __('device-requests.labels.dispense_details') }}</h3>
                @include('livewire.device-request.record-details', ['record' => $details])
            @endif
        </x-slot>
        <x-slot name="footer">
            <button type="button" class="button-minor" wire:click="$set('showDispenses', false)">
                {{ __('forms.close') }}
            </button>
        </x-slot>
    </x-dialog-modal>
</div>
