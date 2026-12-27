<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <x-confirmation-modal wire:model="showDeletionModal">
        <x-slot name="title">{{ __('care-plan.confirm_delete_activity_title') }}</x-slot>

        <x-slot name="content">{{ __('care-plan.confirm_delete_activity') }}</x-slot>

        <x-slot name="footer">
            <button type="button" class="button-minor" @click="$wire.showDeletionModal = false">
                {{ __('forms.cancel') }}
            </button>
            <button type="button" class="button-danger ms-3" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                {{ __('forms.delete') }}
            </button>
        </x-slot>
    </x-confirmation-modal>
</div>
