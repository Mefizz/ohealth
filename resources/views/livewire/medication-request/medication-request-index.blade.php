<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <x-header-navigation class="items-start">
        <x-slot name="title">{{ __('medication-requests.pharmacy.title') }}</x-slot>

        <x-slot name="navigation">
            <div class="-my-4 flex flex-col">
                <form wire:submit.prevent="search">
                    <div class="flex flex-col gap-2">
                        <label for="requestNumber" class="text-sm font-medium text-gray-900 dark:text-white">
                            {{ __('medication-requests.pharmacy.search_label') }}
                        </label>
                        <div class="flex flex-col items-stretch gap-3 sm:flex-row sm:items-center">
                            <div class="form-group group w-full sm:w-96">
                                <input
                                    type="text"
                                    id="requestNumber"
                                    placeholder=" "
                                    class="input peer"
                                    wire:model="requestNumber"
                                    x-data
                                    x-on:input="
                                        $event.target.value = $event.target.value
                                            .replace(/[^A-Za-z0-9]/g, '')
                                            .replace(/(.{4})(?! $)/g, '$1-')
                                            .toUpperCase()
                                            .slice(0, 19)
                                    "
                                    autocomplete="off"
                                />
                                <label for="requestNumber" class="label"> XXXX-XXXX-XXXX-XXXX </label>
                            </div>

                            <button
                                type="submit"
                                class="button-primary flex items-center justify-center gap-2 self-stretch whitespace-nowrap sm:self-auto"
                            >
                                @icon('search', 'w-4 h-4')
                                <span>{{ __('medication-requests.pharmacy.search_button') }}</span>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </x-slot>
    </x-header-navigation>

    <div class="shift-content mt-8 flow-root pl-3.5">
        <div class="max-w-screen-xl space-y-6">
            @error('requestNumber')
                <p class="text-error">{{ $message }}</p>
            @enderror

            @if ($searchResults !== [])
                <div class="space-y-4">
                    @foreach ($searchResults as $result)
                        @php
                            $isSelected = $form->medicationRequestId === $result['id'];
                            $isActive = \App\Enums\Person\MedicationRequestStatus::resolve($result['status']) === \App\Enums\Person\MedicationRequestStatus::ACTIVE;
                        @endphp
                        <div
                            wire:key="pharmacy-erx-{{ $result['id'] }}"
                            class="rounded-xl border p-5 shadow-sm {{ $isSelected ? 'border-blue-300 bg-blue-50 dark:border-blue-700 dark:bg-gray-800' : 'border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800' }}"
                        >
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <p class="text-lg font-bold text-gray-900 dark:text-white">
                                        № {{ $result['request_number'] ?? $requestNumber }}
                                    </p>
                                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                                        {{ $result['medication_info']['medication_name'] }}
                                    </p>
                                    <p class="text-xs text-gray-500">
                                        {{ __('medication-requests.pharmacy.program', ['name' => $result['medical_program']['name']]) }}
                                    </p>
                                </div>
                                <span class="{{ \App\Enums\Person\MedicationRequestStatus::colorFor($result['status']) }}">
                                    {{ \App\Enums\Person\MedicationRequestStatus::labelFor($result['status']) }}
                                </span>
                            </div>

                            @can('dispense', \App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest::class)
                                @if (!$isSelected && $isActive)
                                    <button
                                        type="button"
                                        class="button-primary mt-4"
                                        wire:click="selectRequest('{{ $result['id'] }}')"
                                        wire:loading.attr="disabled"
                                        wire:target="selectRequest"
                                    >
                                        {{ __('medication-requests.pharmacy.select') }}
                                    </button>
                                @endif
                            @endcan
                        </div>
                    @endforeach
                </div>
            @elseif ($hasSearched)
                <p class="text-sm text-gray-500">{{ __('medication-requests.pharmacy.search_empty') }}</p>
            @else
                <p class="text-sm text-gray-500">{{ __('medication-requests.pharmacy.search_hint') }}</p>
            @endif

            @if ($form->medicationRequestId !== '')
                @include('livewire.medication-request.parts.dispense-form')
            @endif
        </div>
    </div>

    <x-signature-modal method="sign" />
</div>
