<fieldset class="fieldset-card p-4 sm:p-6">
    <legend class="legend">{{ __('care-plan.medication') }}</legend>
    <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
        <div class="form-group group md:col-span-2">
            <label for="prescriptionProgram" class="label">{{ __('device-requests.medical_program') }}</label>
            <select
                id="prescriptionProgram"
                class="input-select peer w-full"
                wire:model.live="form.programId"
                @disabled($isInCarePlan)
            >
                <option value="">{{ __('care-plan.prescription_medication') }}</option>
                @foreach ($this->programs as $program)
                    <option value="{{ $program['id'] }}">{{ $program['name'] }}</option>
                @endforeach
            </select>
            <x-input-error for="form.programId" />
        </div>

        @if (!$isInCarePlan)
            <div class="form-group group md:col-span-2">
                <label for="prescriptionSearch" class="label">{{ __('encounters.eprescription.medication_search') }}</label>
                <div class="flex items-center gap-4">
                    <input
                        type="text"
                        id="prescriptionSearch"
                        class="input peer w-full"
                        placeholder="{{ __('encounters.eprescription.medication_search_placeholder') }}"
                        wire:model="medicationQuery"
                        wire:keydown.enter.prevent="searchMedications"
                    />
                    <button
                        type="button"
                        class="button-primary shrink-0"
                        wire:click="searchMedications"
                        wire:loading.attr="disabled"
                        wire:target="searchMedications"
                    >
                        {{ __('forms.search') }}
                    </button>
                </div>
            </div>
            @if ($foundMedications !== [])
                <ul class="max-h-64 space-y-2 overflow-y-auto rounded-lg border border-gray-200 p-3 md:col-span-2 dark:border-gray-600">
                    @foreach ($foundMedications as $found)
                        <li wire:key="medication-{{ $found['uuid'] }}">
                            <button
                                type="button"
                                class="w-full rounded-md border border-gray-200 px-3 py-2 text-left text-sm hover:border-blue-300 dark:border-gray-600 dark:text-gray-100"
                                wire:click="selectMedication('{{ $found['uuid'] }}')"
                            >
                                <span class="block font-medium">{{ $found['name'] }}</span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">
                                    {{ __('encounters.eprescription.innm') }}: {{ $found['ingredients'] }}
                                </span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @elseif ($isMedicationSearched)
                <p class="text-sm text-gray-500 md:col-span-2" role="status">{{ __('medication-requests.medications_not_found') }}</p>
            @endif
        @endif

        <div class="form-group group md:col-span-2">
            <label for="prescriptionMedication" class="label required">{{ __('encounters.eprescription.selected_medication') }}</label>
            <input
                type="text"
                id="prescriptionMedication"
                class="input peer w-full"
                value="{{ $form->medicationName }}"
                placeholder="{{ __('encounters.eprescription.medication_not_selected') }}"
                readonly
            />
            <x-input-error for="form.medicationId" />
        </div>

        <div class="form-group group">
            <label for="prescriptionQuantity" class="label required">
                {{ __('care-plan.quantity') }} @if ($form->quantityCode !== '') ({{ $form->quantityCode }}) @endif
            </label>
            @if ($this->quantityOptions !== [])
                <select id="prescriptionQuantity" class="input-select peer w-full" wire:model="form.quantity">
                    <option value="">{{ __('forms.select') }}</option>
                    @foreach ($this->quantityOptions as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </select>
            @else
                <input type="number" id="prescriptionQuantity" min="0" step="any" class="input peer w-full" wire:model="form.quantity" />
            @endif
            <x-input-error for="form.quantity" />
        </div>

        @if (($medication['containerVolumes'] ?? []) !== [] || $form->containerVolume !== '')
            <div class="form-group group">
                <label for="prescriptionContainer" class="label">
                    {{ __('medication-requests.container_volume') }} ({{ $form->containerUnit }})
                </label>
                <select id="prescriptionContainer" class="input-select peer w-full" wire:model="form.containerVolume">
                    <option value="">{{ __('medication-requests.any_container') }}</option>
                    @foreach ($medication['containerVolumes'] ?? [$form->containerVolume] as $volume)
                        <option value="{{ $volume }}">{{ $volume }}</option>
                    @endforeach
                </select>
                <x-input-error for="form.containerVolume" />
            </div>
        @endif
    </div>
</fieldset>
