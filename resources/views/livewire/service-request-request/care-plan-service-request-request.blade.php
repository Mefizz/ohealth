@use(Illuminate\Support\Facades\Lang)

<div
    x-data="{ showDrawer: $wire.entangle('showDrawer').live }"
    @close-drawers.window="showDrawer = false"
>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <div
        x-show="showDrawer"
        x-transition:enter="transition ease-out duration-300"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        x-cloak
        @click="showDrawer = false"
        class="fixed top-0 right-0 h-screen bg-gray-900/50 pt-20"
        style="z-index: 46; width: calc(80% - 30px)"
    ></div>

    <div
        id="referral-form-drawer-right"
        x-show="showDrawer"
        x-transition:enter="transition ease-out duration-300"
        x-transition:enter-start="translate-x-full"
        x-transition:enter-end="translate-x-0"
        x-transition:leave="transition ease-in duration-200"
        x-transition:leave-start="translate-x-0"
        x-transition:leave-end="translate-x-full"
        x-cloak
        class="fixed top-0 right-0 h-screen overflow-y-auto bg-white p-4 pt-20 shadow-2xl dark:bg-gray-800"
        style="z-index: 47; width: calc(80% - 60px)"
        tabindex="-1"
    >
        <h3 class="modal-header">
            <x-ehealth-marker />
            {{ __('care-plan.issue_referral_drawer_title') }}
        </h3>

        @if ($activityId !== null)
            <form wire:submit="prepareSignature">
                <fieldset class="fieldset">
                    <legend class="legend">Основні дані</legend>
                    <div class="mb-4 grid grid-cols-1 gap-6 md:grid-cols-2">
                        <div class="form-group group">
                            <label class="label">План лікування</label>
                            <input
                                type="text"
                                class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                                value="{{ $carePlanTitle }}"
                                disabled
                            />
                        </div>
                        <div class="form-group group">
                            <label class="label">Призначення (Activity)</label>
                            <input
                                type="text"
                                class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                                value="{{ $activityName !== '' ? $activityName : 'Призначення' }}"
                                disabled
                            />
                        </div>
                    </div>

                    <div class="mb-4 grid grid-cols-1 gap-6 md:grid-cols-2">
                        <div class="form-group group">
                            <label class="label">Послуга / Виріб (код)</label>
                            <input
                                type="text"
                                class="input cursor-not-allowed bg-gray-50 font-medium text-gray-900 dark:bg-gray-700 dark:text-white"
                                value="{{ $serviceName }}"
                                disabled
                            />
                        </div>
                        <div class="form-group group">
                            <label class="label">Тип документа</label>
                            <input
                                type="text"
                                class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                                value="{{ __('care-plan.document_type_service_referral') }}"
                                disabled
                            />
                        </div>
                    </div>
                </fieldset>

                <fieldset class="fieldset">
                    <legend class="legend">Термін дії та Кількість</legend>

                    <div class="mb-4 grid grid-cols-1 gap-6 md:grid-cols-3">
                        @foreach (['startedAt' => 'start', 'endedAt' => 'end'] as $field => $period)
                            <div class="grid grid-cols-1 gap-6">
                                <div class="form-group">
                                    <div class="datepicker-wrapper" wire:key="care-plan-referral-date-{{ $field }}">
                                        <input
                                            type="text"
                                            id="carePlanReferral-{{ $field }}"
                                            wire:model="form.{{ $field }}"
                                            class="datepicker-input with-leading-icon input peer @error('form.' . $field) input-error @enderror"
                                            placeholder="{{ __('referrals.period_fields.date_placeholder') }}"
                                            autocomplete="off"
                                            datepicker-autohide
                                            datepicker-format="{{ frontendDateFormat() }}"
                                            datepicker-min-date="{{ today()->format(config('app.date_format')) }}"
                                        />
                                        <label for="carePlanReferral-{{ $field }}" class="wrapped-label required">
                                            {{ $period === 'start' ? __('forms.start_date') : __('forms.end_date') }}
                                        </label>
                                    </div>
                                    <x-input-error for="form.{{ $field }}" />
                                </div>
                                <div class="form-group">
                                    <input
                                        id="carePlanReferral-{{ $period }}Time"
                                        type="text"
                                        wire:model="form.{{ $period }}Time"
                                        class="timepicker-uk input peer"
                                        autocomplete="off"
                                        placeholder="{{ __('referrals.period_fields.time_placeholder') }}"
                                    />
                                    <label for="carePlanReferral-{{ $period }}Time" class="label required">
                                        {{ __('referrals.period_fields.' . $period . '_time') }}
                                    </label>
                                    <x-input-error for="form.{{ $period }}Time" />
                                </div>
                            </div>
                        @endforeach
                        <div class="form-group group">
                            <label class="label">Кількість*</label>
                            <div class="flex gap-2">
                                <input
                                    type="number"
                                    step="1"
                                    min="1"
                                    class="input peer w-full"
                                    wire:model="form.quantity"
                                />
                                <span class="inline-flex items-center rounded-r-md border border-l-0 border-gray-300 bg-gray-50 px-3 text-sm text-gray-500 dark:border-gray-600 dark:bg-gray-700">
                                    од.
                                </span>
                            </div>
                            @if ($remainingQuantity !== null)
                                <p class="mt-1 text-xs text-gray-500">
                                    {{ __('care-plan.referral_remaining_quantity', ['quantity' => $remainingQuantity]) }}
                                </p>
                            @endif
                            <x-input-error for="form.quantity" />
                        </div>
                    </div>

                    <div class="mb-4 grid grid-cols-1 gap-6 md:grid-cols-2">
                        <div class="form-group group">
                            <label class="label">Категорія направлення*</label>
                            @if ($categories !== [])
                                <select class="input-select peer" wire:model.live="form.category">
                                    <option value="">{{ __('forms.select') }}</option>
                                    @foreach ($categories as $categoryCode => $categoryLabel)
                                        <option value="{{ $categoryCode }}">{{ $categoryLabel }}</option>
                                    @endforeach
                                </select>
                            @else
                                @php
                                    $categoryKey = 'care-plan.referral_category.' . $form->category;
                                @endphp
                                <input
                                    type="text"
                                    class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                                    value="{{ Lang::has($categoryKey) ? __($categoryKey) : $form->category }}"
                                    disabled
                                />
                            @endif
                            <x-input-error for="form.category" />
                        </div>

                        <div class="form-group group">
                            <label class="label">{{ __('care-plan.priority') }}*</label>
                            <select class="input-select peer w-full" wire:model="form.priority">
                                @foreach ($form->priorityOptions() as $code => $description)
                                    <option value="{{ $code }}">{{ $description }}</option>
                                @endforeach
                            </select>
                            <x-input-error for="form.priority" />
                        </div>
                    </div>

                    @if ($form->isHospitalization())
                        <div class="form-group group mb-4">
                            <label class="label">{{ __('encounters.referral_performer_speciality') }}*</label>
                            <select class="input-select peer w-full" wire:model="form.performerType">
                                <option value="">{{ __('forms.select') }}</option>
                                @foreach ($form->hospitalizationSpecialityOptions() as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <p class="mt-1 text-xs text-gray-500">{{ __('referrals.hospitalization_speciality_help') }}</p>
                            <x-input-error for="form.performerType" />
                        </div>
                    @endif

                    @if ($form->programId !== '')
                        <div class="form-group group mb-4">
                            <label class="label">Медична програма</label>
                            <input
                                type="text"
                                class="input cursor-not-allowed bg-gray-50 dark:bg-gray-700"
                                value="{{ $programName }}"
                                disabled
                            />
                        </div>
                    @endif
                </fieldset>

                <fieldset class="fieldset">
                    <legend class="legend">Додаткова інформація</legend>

                    <div class="form-group group mb-4">
                        <label class="label">Нотатка / Обґрунтування лікаря</label>
                        <textarea
                            class="block w-full rounded-2xl border border-gray-200 bg-white p-4 text-sm text-gray-900 focus:border-blue-500 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder-gray-400 dark:focus:border-blue-500 dark:focus:ring-blue-500"
                            rows="3"
                            placeholder="Вкажіть додаткову інформацію до направлення"
                            wire:model="form.note"
                        ></textarea>
                        <x-input-error for="form.note" />
                    </div>

                    <div class="form-group group mb-4">
                        <label class="label">{{ __('care-plan.referral_patient_instruction') }}</label>
                        <textarea
                            class="block w-full rounded-2xl border border-gray-200 bg-white p-4 text-sm text-gray-900 focus:border-blue-500 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder-gray-400 dark:focus:border-blue-500 dark:focus:ring-blue-500"
                            rows="2"
                            placeholder="{{ __('care-plan.referral_patient_instruction_placeholder') }}"
                            wire:model="form.patientInstruction"
                        ></textarea>
                        <x-input-error for="form.patientInstruction" />
                    </div>

                    @if ($authMethods !== [])
                        <div class="form-group group mb-4">
                            <label class="label">{{ __('care-plan.referral_inform_with') }}</label>
                            <select class="input-select peer w-full" wire:model="form.informWith">
                                <option value="">{{ __('forms.select') }}</option>
                                @foreach ($authMethods as $method)
                                    <option value="{{ $method['uuid'] }}">{{ $method['label'] }}</option>
                                @endforeach
                            </select>
                            <x-input-error for="form.informWith" />
                        </div>
                    @endif

                    @if ($reasons !== [])
                        <div class="form-group group mb-4">
                            <label class="label">{{ __('care-plan.referral_reason_reference') }}</label>
                            <div class="space-y-1 rounded-xl border border-gray-100 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-700/50">
                                @foreach ($reasons as $reason)
                                    @php
                                        $reasonTypeKey = 'care-plan.reason_reference_types.' . strtolower($reason['type']);
                                    @endphp
                                    <div class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-400">
                                        <span class="badge badge-minor">{{ Lang::has($reasonTypeKey) ? __($reasonTypeKey) : $reason['type'] }}</span>
                                        <span class="text-gray-800 dark:text-gray-200">{{ $reason['name'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if ($form->supportingInfo !== [])
                        <div class="form-group group mb-4">
                            <label class="label">{{ __('care-plan.referral_supporting_info') }}</label>
                            <div class="space-y-1 rounded-xl border border-gray-100 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-700/50">
                                @foreach ($form->supportingInfo as $info)
                                    @php
                                        $supportTypeKey = 'care-plan.reason_reference_types.' . strtolower($info['type']);
                                    @endphp
                                    <div class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-400">
                                        <span class="badge badge-minor">{{ Lang::has($supportTypeKey) ? __($supportTypeKey) : $info['type'] }}</span>
                                        <span class="font-mono text-gray-800 dark:text-gray-200">{{ $info['uuid'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </fieldset>

                <div class="mt-6 flex justify-start gap-3">
                    <button type="button" class="button-minor" @click="showDrawer = false">
                        {{ __('forms.cancel') }}
                    </button>
                    <button
                        type="button"
                        class="button-primary"
                        wire:click="save"
                        wire:loading.attr="disabled"
                        wire:target="save,prepareSignature"
                    >
                        {{ __('forms.save') }}
                    </button>
                    <button
                        type="submit"
                        class="button-primary"
                        wire:loading.attr="disabled"
                        wire:target="save,prepareSignature"
                    >
                        {{ __('forms.save_and_sign') }}
                    </button>
                </div>
            </form>
        @endif
    </div>
</div>
