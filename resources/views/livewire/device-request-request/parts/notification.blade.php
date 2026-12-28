<fieldset class="fieldset-card p-4 sm:p-6">
    <legend class="legend">{{ __('forms.authentication') }}</legend>
    <div class="form-group group">
        <label for="deviceInformWith" class="label">{{ __('device-requests.form.auth_method') }}</label>
        <select id="deviceInformWith" class="input-select peer w-full" wire:model.live="form.informWith">
            <option value="">{{ __('device-requests.form.default_auth_method') }}</option>
            @foreach ($authMethods as $method)
                <option value="{{ $method['uuid'] }}">
                    {{ __('device-requests.auth_types.' . $method['type']) }} {{ $method['phone'] }}
                </option>
            @endforeach
        </select>
        <x-input-error for="form.informWith" />
    </div>
    @if ($this->phoneNumber !== '')
        <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">
            {{ __('device-requests.form.phone') }}: {{ $this->phoneNumber }}. {{ __('device-requests.form.phone_hint') }}
        </p>
        @if ($form->confirmedPhone === $this->phoneNumber)
            <p class="mt-2 text-sm" role="status">{{ __('device-requests.form.phone_confirmed') }}</p>
        @else
            <div class="mt-4 flex flex-wrap gap-4">
                <button type="button" class="button-minor" wire:click="confirmPhoneNumber">
                    {{ __('device-requests.form.confirm_phone') }}
                </button>
                <button type="button" class="button-minor" wire:click="refusePhoneNumber">
                    {{ __('medication-requests.phone_not_confirmed_action') }}
                </button>
            </div>
        @endif
        <x-input-error for="form.confirmedPhone" />
    @endif
</fieldset>
