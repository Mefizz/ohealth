<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    @if ($form->uuid !== '')
        <x-signature-modal method="sign">
            <x-slot:customFields>
                <div class="space-y-4">
                    <div>
                        <label class="default-label" for="prescription-reject-reason-code"
                            >{{ __('medication-requests.reject_reason_code') }} *</label>
                        <select id="prescription-reject-reason-code" wire:model="form.rejectReasonCode" class="input-modal">
                            <option value="">{{ __('forms.select') }}</option>
                            @foreach ($this->reasons as $code => $description)
                                <option value="{{ $code }}">{{ $description }}</option>
                            @endforeach
                        </select>
                        @error('form.rejectReasonCode')
                            <p class="text-error">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label class="default-label" for="prescription-reject-reason">{{ __('medication-requests.reject_reason') }}</label>
                        <textarea id="prescription-reject-reason" wire:model="form.rejectReason" class="input-modal"></textarea>
                    </div>
                </div>
            </x-slot:customFields>
        </x-signature-modal>
    @endif
</div>
