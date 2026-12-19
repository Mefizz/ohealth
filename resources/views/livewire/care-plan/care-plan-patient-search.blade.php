<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <x-header-navigation class="items-start">
        <x-slot name="title">{{ __('care-plan.new_care_plan') }}</x-slot>
    </x-header-navigation>

    <section class="section-form mt-4">
        <div class="shift-content w-full max-w-7xl px-4 py-6 lg:py-10">
            <form wire:submit="search" class="mb-6 w-full">
                <div class="mb-4 flex items-center gap-1.5 font-semibold text-gray-900 dark:text-gray-100">
                    @icon('search-outline', 'w-4.5 h-4.5')
                    <p>{{ __('patients.patient_search') }}</p>
                </div>

                <div class="form-row-3">
                    <div class="form-group group">
                        <input
                            wire:model="form.firstName"
                            type="text"
                            name="firstName"
                            id="firstName"
                            class="input peer @error('form.firstName') input-error @enderror"
                            placeholder=" "
                            autocomplete="off"
                        />
                        <label for="firstName" class="label">{{ __('forms.first_name') }}</label>
                        @error('form.firstName')
                            <p class="text-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="form-group group">
                        <input
                            wire:model="form.lastName"
                            type="text"
                            name="lastName"
                            id="lastName"
                            class="input peer @error('form.lastName') input-error @enderror"
                            placeholder=" "
                            autocomplete="off"
                        />
                        <label for="lastName" class="label">{{ __('forms.last_name') }}</label>
                        @error('form.lastName')
                            <p class="text-error">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="form-group group">
                        <div class="datepicker-wrapper">
                            <input
                                wire:model="form.birthDate"
                                datepicker-max-date="{{ now()->format(config('app.date_format')) }}"
                                type="text"
                                name="birthDate"
                                id="birthDate"
                                class="datepicker-input with-leading-icon input peer @error('form.birthDate') input-error @enderror"
                                placeholder=" "
                                autocomplete="off"
                            />
                            <label for="birthDate" class="wrapped-label">{{ __('forms.birth_date') }}</label>
                        </div>
                        @error('form.birthDate')
                            <p class="text-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <x-buttons.search class="mt-4" wire:loading.attr="disabled" wire:target="search" />
            </form>

            @if ($patients !== [])
                <x-tables.index
                    :columns="[
                        ['label' => __('care-plan.patient')],
                        ['label' => __('forms.birth_date')],
                        ['label' => __('forms.actions'), 'class' => 'text-center'],
                    ]"
                >
                    @foreach ($patients as $patient)
                        <tr wire:key="patient-{{ $patient['id'] }}">
                            <td class="font-medium text-gray-900 dark:text-white">{{ $patient['name'] }}</td>
                            <td>{{ $patient['birthDate'] ?? '-' }}</td>
                            <td class="text-center">
                                <a
                                    href="{{ route('care-plan.create', [legalEntity(), $patient['id']]) }}"
                                    wire:navigate
                                    class="button-primary-outline px-4 py-1.5 text-sm"
                                >
                                    {{ __('forms.select') }}
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @endif
        </div>
    </section>
</div>
