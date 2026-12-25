<fieldset class="fieldset !mb-6 !max-w-full !rounded-xl !border-gray-100 bg-white !p-6 !shadow-none dark:!border-gray-700 dark:bg-gray-800">
    <legend class="legend">{{ __('care-plan.patient_data') ?? 'Дані пацієнта' }}</legend>

    <div class="form-row-2">
        <div class="form-group group relative">
            <input
                type="text"
                name="patient"
                id="patient"
                class="input peer"
                placeholder=" "
                autocomplete="off"
                wire:model="form.patient"
                readonly
                required
            />

            <label for="patient" class="label" title="{{ __('ehealth-marking.label') }}">
                {{ __('care-plan.patient') }}
            </label>

            @error('form.patient')
                <p class="text-error" id="error-form-patient">{{ $message }}</p>
            @enderror
        </div>

        <div class="form-group group">
            <input
                type="text"
                name="medical_number"
                id="medical_number"
                class="input peer"
                placeholder=" "
                autocomplete="off"
                wire:model="form.medical_number"
                readonly
                required
            />

            <label for="medical_number" class="label" title="{{ __('ehealth-marking.local') }}">
                {{ __('care-plan.medical_number') ?? 'Медичний запис №' }}
            </label>
            @error('form.medical_number')
                <p class="text-error" id="error-form-medical_number">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="form-row-2 mt-5">
        <div class="form-group group">
            <input
                type="text"
                name="encounter"
                id="encounter"
                class="input peer"
                placeholder=" "
                value="№ {{ $encounterId }}"
                readonly
            />
            <label for="encounter" class="label" title="{{ __('ehealth-marking.label') }}">
                {{ __('care-plan.encounter') }}
            </label>
            @error('form.encounter')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>
</fieldset>
