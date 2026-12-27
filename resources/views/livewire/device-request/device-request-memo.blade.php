@assets
    <script src="{{ asset('js/print-sandboxed.js') }}"></script>
@endassets

<div @device-request-memo-prepared.window="window.printSandboxedHtml($event.detail.html)" x-data>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <x-dialog-modal wire:model="showSmsModal">
        <x-slot name="title">{{ __('device-requests.patient.actions.sms') }}</x-slot>
        <x-slot name="content">
            <p class="mb-4">{{ __('device-requests.labels.sms_hint') }}: {{ $form->phone }}</p>
            <label class="flex items-center gap-2">
                <input type="checkbox" class="default-checkbox" wire:model="form.isPhoneConfirmed" />
                {{ __('device-requests.labels.phone_confirmed') }}
            </label>
            @error('form.isPhoneConfirmed')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </x-slot>
        <x-slot name="footer">
            <div class="flex flex-wrap gap-3">
                <button type="button" class="button-minor" wire:click="$set('showSmsModal', false)">
                    {{ __('forms.cancel') }}
                </button>
                <button
                    type="button"
                    wire:click="resendSms"
                    wire:loading.attr="disabled"
                    wire:target="resendSms"
                    class="button-primary-outline"
                >
                    {{ __('device-requests.patient.actions.sms') }}
                </button>
            </div>
        </x-slot>
    </x-dialog-modal>
</div>
