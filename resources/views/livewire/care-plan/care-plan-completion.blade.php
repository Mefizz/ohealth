<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <x-dialog-modal wire:model="showCompletionModal">
        <x-slot name="title">{{ __('care-plan.complete_care_plan') }}</x-slot>

        <x-slot name="content">
            <p class="mb-4 text-sm text-gray-600 dark:text-gray-400">{{ __('care-plan.complete_care_plan_confirmation') }}</p>
            @if ($showCompletionModal)
                @include('livewire.care-plan.parts.status-reason', [
                    'id' => 'care-plan-completion-reason',
                    'warning' => __('care-plan.complete_care_plan_irreversible_warning'),
                ])
            @endif
        </x-slot>

        <x-slot name="footer">
            <button type="button" class="button-minor" @click="$wire.showCompletionModal = false">
                {{ __('forms.cancel') }}
            </button>
            <button type="button" class="button-primary ml-3" wire:click="complete" wire:loading.attr="disabled" wire:target="complete">
                {{ __('care-plan.complete_care_plan') }}
            </button>
        </x-slot>
    </x-dialog-modal>
</div>
