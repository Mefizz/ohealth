<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <x-dialog-modal wire:model="showCompletionModal">
        <x-slot name="title">{{ __('care-plan.complete_activity') }}</x-slot>

        <x-slot name="content">
            @if ($showCompletionModal)
                @include('livewire.care-plan.parts.status-reason', [
                    'id' => 'care-plan-activity-completion-reason',
                    'warning' => __('care-plan.complete_activity_irreversible_warning'),
                ])
                <div class="mt-4">
                    <label for="care-plan-activity-outcome" class="default-label">
                        {{ __('care-plan.outcome_dictionary') }} *
                    </label>
                    <select id="care-plan-activity-outcome" class="input-modal" wire:model="form.outcome">
                        <option value="">{{ __('forms.select') }}</option>
                        @foreach ($this->outcomes as $code => $description)
                            <option value="{{ $code }}" wire:key="care-plan-activity-outcome-{{ $code }}">{{ $description }}</option>
                        @endforeach
                    </select>
                    @error('form.outcome')
                        <p class="text-error">{{ $message }}</p>
                    @enderror
                </div>
            @endif
        </x-slot>

        <x-slot name="footer">
            <button type="button" class="button-minor" @click="$wire.showCompletionModal = false">
                {{ __('forms.cancel') }}
            </button>
            <button type="button" class="button-primary ml-3" wire:click="complete" wire:loading.attr="disabled" wire:target="complete">
                {{ __('care-plan.complete_activity') }}
            </button>
        </x-slot>
    </x-dialog-modal>
</div>
