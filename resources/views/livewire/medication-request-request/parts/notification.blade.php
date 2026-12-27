@if (!$form->isNotificationDisabled())
    <fieldset class="fieldset-card p-4 sm:p-6">
        <legend class="legend">{{ __('forms.authentication') }}</legend>
        <div class="flex flex-col gap-4 md:flex-row md:items-end">
            <div class="form-group group flex-1">
                <label for="prescriptionInformWith" class="label">{{ __('encounters.eprescription.patient_authentication') }}</label>
                <select id="prescriptionInformWith" class="input-select peer w-full" wire:model="form.informWith">
                    <option value="">{{ __('encounters.eprescription.select_authentication') }}</option>
                    @foreach ($authMethods as $method)
                        <option value="{{ $method['uuid'] }}">{{ $method['label'] }}</option>
                    @endforeach
                </select>
                <x-input-error for="form.informWith" />
            </div>
            <button type="button" class="button-minor" wire:click="refusePhoneNumber">
                {{ __('medication-requests.phone_not_confirmed_action') }}
            </button>
        </div>
    </fieldset>
@endif
