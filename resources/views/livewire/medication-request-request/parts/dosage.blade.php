<fieldset class="fieldset-card p-4 sm:p-6">
    <legend class="legend">{{ __('encounters.eprescription.dosage') }}</legend>
    <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
        <div class="form-group group md:col-span-2">
            <label for="prescriptionSignature" class="label required">{{ __('medication-requests.signatura') }}</label>
            <input type="text" id="prescriptionSignature" class="input peer w-full" wire:model="form.signature" />
            <x-input-error for="form.signature" />
        </div>
        <div class="form-group group">
            <label for="prescriptionSingleDose" class="label required">
                {{ __('encounters.eprescription.max_dose_per_administration') }}
                @if ($form->quantityCode !== '') ({{ $form->quantityCode }}) @endif
            </label>
            <input
                type="number"
                id="prescriptionSingleDose"
                min="0"
                step="any"
                class="input peer w-full"
                wire:model="form.maxDosePerAdministration"
            />
            <x-input-error for="form.maxDosePerAdministration" />
        </div>
        <div class="form-group group">
            <label for="prescriptionDailyDose" class="label required">
                {{ __('encounters.eprescription.max_dose_per_period') }}
                @if ($form->quantityCode !== '') ({{ $form->quantityCode }}) @endif
            </label>
            <input
                type="number"
                id="prescriptionDailyDose"
                min="0"
                step="any"
                class="input peer w-full"
                wire:model.blur="form.maxDosePerPeriod"
            />
            <x-input-error for="form.maxDosePerPeriod" />
        </div>
        @if ($this->doseWarnings !== [])
            <div
                class="rounded-lg border border-yellow-300 bg-yellow-50 p-4 text-sm text-yellow-800 md:col-span-2 dark:bg-gray-800 dark:text-yellow-300"
                role="alert"
            >
                @foreach ($this->doseWarnings as $warning)
                    <p>{{ $warning }}</p>
                @endforeach
                <label class="mt-3 flex items-center gap-2">
                    <input type="checkbox" class="default-checkbox" wire:model="form.isDoseExcessConfirmed" />
                    {{ __('medication-requests.confirm_dose_excess') }}
                </label>
                <x-input-error for="form.isDoseExcessConfirmed" />
            </div>
        @endif
        <div class="form-group">
            <x-forms.date
                wire:model.live="form.startedAt"
                name="prescriptionStartedAt"
                id="prescriptionStartedAt"
                required
                :label="__('encounters.eprescription.course_start')"
                error="form.startedAt"
            />
            <x-input-error for="form.startedAt" />
        </div>
        <div class="form-group group">
            <label for="prescriptionDuration" class="label required">{{ __('medication-requests.duration_days') }}</label>
            <input
                type="number"
                id="prescriptionDuration"
                min="1"
                max="{{ $form->maxDurationDays() }}"
                class="input peer w-full"
                wire:model.blur="form.durationDays"
            />
            @if ($form->endedAt !== '')
                <p class="mt-1 text-xs text-gray-500">{{ __('encounters.eprescription.course_end') }}: {{ $form->endedAt }}</p>
            @endif
            <x-input-error for="form.durationDays" />
        </div>
        <div class="form-group group md:col-span-2">
            <label for="prescriptionInstruction" class="label">{{ __('referrals.registry.patient_instruction') }}</label>
            <textarea id="prescriptionInstruction" rows="2" class="textarea w-full" wire:model="form.patientInstruction"></textarea>
            <x-input-error for="form.patientInstruction" />
        </div>
        <div class="form-group group md:col-span-2">
            <label for="prescriptionNote" class="label">{{ __('medication-requests.note') }}</label>
            <textarea id="prescriptionNote" rows="2" class="textarea w-full" wire:model="form.note"></textarea>
            <x-input-error for="form.note" />
        </div>
    </div>
</fieldset>
