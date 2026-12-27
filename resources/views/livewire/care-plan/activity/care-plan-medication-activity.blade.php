<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <x-dialog-drawer
        id="care-plan-medication-activity-drawer"
        x-model="$wire.showDrawer"
        maxWidth="4/5"
        zIndex="40"
        overlayWidth="100%"
        onCloseClick="$wire.showDrawer = false"
    >
        <x-slot name="title">
            <x-ehealth-marker />
            {{ $activityId === null ? __('care-plan.new_medication_prescription') : __('care-plan.edit_medication_prescription') }}
        </x-slot>

        @if ($showDrawer)
            <form wire:submit="save">
                <fieldset class="fieldset">
                    <legend class="legend">{{ __('care-plan.main_data') }}</legend>
                    <div class="form-row-2">
                        <div class="form-group group">
                            <label for="care-plan-medication-activity-program" class="label required">{{ __('care-plan.program') }}</label>
                            <select
                                id="care-plan-medication-activity-program"
                                class="input-select peer"
                                wire:model.live="form.programId"
                            >
                                @foreach ($this->programs as $programId => $programName)
                                    <option value="{{ $programId }}" wire:key="care-plan-medication-activity-program-{{ $programId }}">
                                        {{ $programName }}
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error for="form.programId" />
                        </div>
                        <div class="form-group group">
                            <label for="care-plan-medication-activity-search" class="label">
                                {{ __('encounters.eprescription.medication_search') }}
                            </label>
                            <div class="flex items-center gap-4">
                                <input
                                    type="text"
                                    id="care-plan-medication-activity-search"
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
                    </div>

                    @if ($foundMedications !== [])
                        <ul class="mb-6 max-h-64 space-y-2 overflow-y-auto rounded-lg border border-gray-200 p-3 dark:border-gray-600">
                            @foreach ($foundMedications as $found)
                                <li wire:key="care-plan-medication-activity-found-{{ $found['uuid'] }}">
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
                        <p class="mb-6 text-sm text-gray-500 dark:text-gray-400" role="status">
                            {{ __('medication-requests.medications_not_found') }}
                        </p>
                    @endif

                    <div class="form-row">
                        <label for="care-plan-medication-activity-medication" class="label required">
                            {{ __('encounters.eprescription.selected_medication') }}
                        </label>
                        <input
                            type="text"
                            id="care-plan-medication-activity-medication"
                            class="input peer w-full"
                            value="{{ $medication['name'] ?? '' }}"
                            placeholder="{{ __('encounters.eprescription.medication_not_selected') }}"
                            readonly
                        />
                        <x-input-error for="form.productId" />
                    </div>

                    <div class="form-row-2">
                        @foreach (['quantity' => __('care-plan.quantity'), 'dailyAmount' => __('care-plan.daily_amount')] as $field => $label)
                            <div class="form-group group" wire:key="care-plan-medication-activity-{{ $field }}">
                                <label for="care-plan-medication-activity-{{ $field }}" class="label required">
                                    {{ $label }} @if ($form->quantityCode !== '') ({{ $form->quantityCode }}) @endif
                                </label>
                                <input
                                    type="number"
                                    id="care-plan-medication-activity-{{ $field }}"
                                    min="0"
                                    step="any"
                                    class="input peer w-full"
                                    wire:model="form.{{ $field }}"
                                />
                                <x-input-error for="form.{{ $field }}" />
                            </div>
                        @endforeach
                    </div>
                    <div class="form-row-2">
                        @include('livewire.care-plan.activity.parts.draft-period', ['prefix' => 'care-plan-medication-activity'])
                    </div>
                </fieldset>

                @include('livewire.care-plan.activity.parts.draft-reasons', ['prefix' => 'care-plan-medication-activity'])
                @include('livewire.care-plan.activity.parts.draft-additional', ['prefix' => 'care-plan-medication-activity'])
                @include('livewire.care-plan.activity.parts.draft-actions')
            </form>
        @endif
    </x-dialog-drawer>
</div>
