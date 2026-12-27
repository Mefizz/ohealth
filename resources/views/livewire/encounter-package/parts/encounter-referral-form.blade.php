@use('App\Enums\ResourceType')

@php
    $referralPrototypeEnabled = $referralPrototypeEnabled ?? false;
    $hasReferenceSearch = method_exists($this, 'searchReferralReferenceOptions');
    $hasQuantityUnits = method_exists($this, 'encounterReferralQuantityUnits');
    $quantityUnits = $hasQuantityUnits ? $this->encounterReferralQuantityUnits : ['PIECE' => __('referrals.pcs')];
    if ($referralPrototypeEnabled && !$hasQuantityUnits) {
        try {
            $quantityUnits = dictionary()->basics()->byName('SERVICE_UNIT')->asCodeDescription()->all() + $quantityUnits;
        } catch (\Throwable) {
            // The local preview remains usable while dictionary data is unavailable.
        }
    }
    $referralPrograms = $this->programs;
    if ($referralPrototypeEnabled && !in_array('preview-service-program', array_column($referralPrograms, 'id'), true)) {
        $referralPrograms[] = ['id' => 'preview-service-program', 'name' => __('encounters.referral_layout.test_program'),
            'is_demo' => true, 'medical_program_settings' => ['care_plan_required' => true]];
    }
@endphp
<div
    x-data="{
        prototypeEnabled: @js($referralPrototypeEnabled),
        openServiceCatalog: false,
        openServicePicker: false,
        previewServiceQuery: '',
        previewServices: @js(array_column($prototypeContext['demoReferrals'] ?? [], 'service')),
        programs: @js($referralPrograms),
        editableFields: @js(['serviceId', 'category', 'priority', 'quantity', 'quantityCode', 'startedAt', 'startTime', 'endedAt', 'endTime', 'programId', 'note', 'patientInstruction', 'reasonReference', 'supportingInfo', 'locationReference', 'performerType']),
        get previewServiceResults() {
            const terms = this.previewServiceQuery.trim().toLocaleLowerCase('uk').split(/\s+/).filter(Boolean);
            return this.previewServices.filter(service => terms.every(term => [service.code, service.name].join(' ').toLocaleLowerCase('uk').includes(term)));
        },
        selectPreviewService(service) {
            $wire.set('selectedService', service, false);
            $wire.set('form.serviceId', service.id, false);
            $wire.set('form.category', service.category, false);
            this.openServicePicker = false;
            this.previewServiceQuery = '';
        },
        showProgramInfo: false,
        programInfoId: '',
        referencePickerOpen: false,
        referenceField: 'reasonReference',
        referencePresetType: '',
        init() {
            if (this.prototypeEnabled) {
                this.$dispatch('referral-prototype-form-ready', { form: this.formValues() });
            }
        },
        formValues() {
            return JSON.parse(JSON.stringify(Object.fromEntries(this.editableFields.map((field) => [field, $wire.form[field]]))));
        },
        prototypePayload() {
            const form = this.formValues();
            const unit = this.$el.querySelector('#encounterReferralQuantityUnit');
            const quantityUnitLabel = unit?.selectedOptions[0]?.textContent.trim() || form.quantityCode;
            return {
                form,
                quantityUnitLabel,
                service: JSON.parse(JSON.stringify($wire.selectedService || {})),
                categoryLabel: this.$el.querySelector('#encounterReferralCategory')?.selectedOptions[0]?.textContent.trim() || '',
            };
        },
        restorePrototype(item) {
            if (! this.prototypeEnabled) return;
            for (const [key, value] of Object.entries(item.form || {})) {
                if (this.editableFields.includes(key)) $wire.set('form.' + key, value, false);
            }
            $wire.set('selectedService', item.service?.id ? item.service : null, false);
        },
        previewReferenceKey(record) {
            return (record.type || '') + ':' + (record.uuid || JSON.stringify(record));
        },
        addPreviewReference(field, record) {
            const references = [...($wire.form[field] || [])];
            const key = this.previewReferenceKey(record);
            if (! references.some(reference => this.previewReferenceKey(reference) === key)) references.push(record);
            $wire.set('form.' + field, references, false);
        },
        removePreviewReference(field, record) {
            const key = this.previewReferenceKey(record);
            $wire.set('form.' + field, ($wire.form[field] || []).filter(reference => this.previewReferenceKey(reference) !== key), false);
        },
        referenceName(reference, field) {
            const option = $wire.encounterReferralReferenceOptions?.[(reference.type || '') + ':' + (reference.uuid || '')] || {};
            const name = reference.label || option.label || reference.displayValue || reference.display_value || reference.text || reference.uuid || '—';
            const labels = @js(['episode' => __('episodes.label'), 'condition' => __('conditions.condition_or_diagnosis'), 'observation' => __('observations.label'), 'diagnostic_report' => __('diagnostic-reports.label')]);
            return [field === 'supportingInfo' ? labels[reference.type] : '', name].filter(Boolean).join(' ');
        },
        get selectedProgram() {
            return (
                this.programs.find(
                    (program) =>
                        program.id === $wire.form.programId,
                ) ?? null
            );
        },
        get infoProgram() {
            return (
                this.programs.find(
                    (program) => program.id === this.programInfoId,
                ) ?? null
            );
        },
        selectProgram(id) {
            $wire.set('form.programId', id, ! this.prototypeEnabled);
            this.showProgramInfo = false;
            this.programInfoId = '';
        },
        toggleProgramInfo(id) {
            this.showProgramInfo =
                ! this.showProgramInfo || this.programInfoId !== id;
            this.programInfoId = id;
        },
        isReasonReferenceAdded(uuid) {
            return ($wire.form.reasonReference ?? []).some(
                (record) => record.uuid === uuid,
            );
        },
        isSupportingReferenceAdded(uuid) {
            return ($wire.form.supportingInfo ?? []).some(
                (record) => record.uuid === uuid,
            );
        },
        selectReferenceField(field, presetType = '') {
            this.referenceField = field;
            this.referencePresetType = presetType;
            this.openServiceCatalog = false;
            this.openServicePicker = false;
            this.referencePickerOpen = true;
        },
        setPeriod(from, to) {
            const displayDate = (value) =>
                /^\d{4}-\d{2}-\d{2}$/.test(value)
                    ? value.split('-').reverse().join('.')
                    : value;
            $wire.set(
                'form.startedAt',
                displayDate(from),
                false,
            );
            $wire.set('form.endedAt', displayDate(to), false);
        },
    }"
    @referral-prototype-restore.window="restorePrototype($event.detail.item)"
    @encounter-referral-reason-record-selected.window="
        prototypeEnabled
            ? addPreviewReference('reasonReference', $event.detail.record)
            : $wire.addReferralReference('reasonReference', $event.detail.record.type, $event.detail.record.uuid)
    "
    @encounter-referral-supporting-record-selected.window="
        prototypeEnabled
            ? addPreviewReference('supportingInfo', $event.detail.record)
            : $wire.addReferralReference('supportingInfo', $event.detail.record.type, $event.detail.record.uuid)
    "
    @encounter-referral-service-catalog-close.window="
        openServiceCatalog = false;
        openServicePicker = false;
    "
>
    @php
        $submissionPending = $isSubmissionPending ?? false;
        $preparingSignature = $isSigningRequested ?? false;
        $formDisabled = $submissionPending || $preparingSignature || ($referralReadonly ?? false);
        $referenceLabels = ['condition' => __('encounters.referral_layout.conditions_and_diagnoses'), 'observation' => __('observations.label'), 'diagnostic_report' => __('diagnostic-reports.plural'), 'episode' => __('episodes.plural')];
    @endphp
    @if ($submissionPending)
        <div class="mb-6 rounded-lg border border-gray-200 p-4 dark:border-gray-600" role="status">
            <p>{{ __('referrals.submission_pending') }}</p>
            <button
                type="button"
                class="button-minor mt-3"
                wire:click="$dispatch('sync-service-request-request', { uuid: @js($form->uuid) })"
            >
                {{ __('referrals.submission_check') }}
            </button>
        </div>
    @endif
    <form
        @if ($referralPrototypeEnabled)
            novalidate
            @submit.prevent="$dispatch('referral-prototype-submit', prototypePayload())"
        @else
            wire:submit.prevent="prepareSignature"
        @endif
        class="space-y-6"
    >
        <fieldset @disabled($formDisabled) class="fieldset-card p-4 sm:p-6">
            <legend class="legend">{{ __('encounters.referral_layout.main_data') }}</legend>
            <div class="form-row-2 [&>.form-group]:mb-0! mt-4 mb-0!">
                <div
                    class="form-group group relative"
                    data-referral-service-field
                    :style="{ zIndex: openServicePicker ? 30 : 0 }"
                    @keydown.escape.prevent.stop="openServicePicker = false"
                >
                    <button
                        type="button"
                        id="encounterReferralSelectedService"
                        class="input-select peer relative w-full text-left"
                        @click="
                            openServicePicker = ! openServicePicker;
                            if (openServicePicker) $nextTick(() => $refs.serviceSearch.focus());
                        "
                        :aria-expanded="openServicePicker"
                        aria-controls="encounterReferralServiceOptions"
                    >
                        <span x-text="$wire.selectedService?.name ? [$wire.selectedService.code, $wire.selectedService.name].filter(Boolean).join(' — ') : @js(__('encounters.select_service'))"></span>
                        <span class="pointer-events-none absolute top-3 right-2 h-4 w-4" aria-hidden="true">
                            @icon('chevron-down', 'h-4 w-4 text-gray-500')
                        </span>
                    </button>
                    <label
                        for="encounterReferralSelectedService"
                        class="label required border-0!"
                    >{{ __('encounters.service') }}</label>
                    <x-input-error for="form.serviceId" />
                    <div
                        id="encounterReferralServiceOptions"
                        x-show="openServicePicker"
                        x-cloak
                        @click.outside="openServicePicker = false"
                        class="absolute top-full left-0 z-40 mt-2 w-full rounded-lg border border-gray-200 bg-white p-3 shadow-lg dark:border-gray-600 dark:bg-gray-800"
                    >
                        <div class="flex items-center gap-2">
                            <input
                                x-ref="serviceSearch"
                                type="search"
                                name="referral_service_query"
                                autocomplete="off"
                                id="encounterReferralServiceSearch"
                                class="peer input w-full"
                                placeholder="{{ __('encounters.referral_drawer.service_search_placeholder') }}"
                                @if ($referralPrototypeEnabled)
                                    x-model="previewServiceQuery"
                                    @keydown.enter.prevent
                                @else
                                    wire:model="serviceQuery"
                                    wire:keydown.enter.prevent="searchServices"
                                @endif
                                aria-label="{{ __('encounters.referral_drawer.service_search_placeholder') }}"
                            />
                            <button
                                type="button"
                                class="button-primary shrink-0"
                                @if ($referralPrototypeEnabled)
                                    @click="$refs.serviceSearch.focus()"
                                @else
                                    wire:click="searchServices"
                                @endif
                                aria-label="{{ __('forms.search') }}"
                            >
                                @icon('search-outline', 'h-4 w-4')
                            </button>
                        </div>
                        <div class="mt-3">
                            @if ($referralPrototypeEnabled)
                                <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">
                                    {{ __('encounters.referral_layout.preview_services') }}
                                </p>
                                <div class="max-h-64 space-y-2 overflow-y-auto">
                                    <template x-for="service in previewServiceResults" :key="service.id">
                                        <button
                                            type="button"
                                            @click="selectPreviewService(service)"
                                            class="w-full rounded-md border border-gray-200 bg-white px-3 py-2 text-left text-sm transition-colors hover:border-blue-300 hover:bg-blue-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 dark:hover:border-blue-400 dark:hover:bg-gray-700"
                                        >
                                            <span x-text="service.code + ' — ' + service.name"></span>
                                        </button>
                                    </template>
                                    <p
                                        x-show="! previewServiceResults.length"
                                        class="p-3 text-sm text-gray-500 dark:text-gray-400"
                                    >
                                        {{ __('encounters.referral_drawer.services_not_found') }}
                                    </p>
                                </div>
                            @else
                                @if ($foundServices !== [])
                                    <div class="max-h-64 space-y-2 overflow-y-auto rounded-lg border border-gray-200 p-3 md:col-span-2 dark:border-gray-600 dark:bg-gray-900/40">
                                        @foreach ($foundServices as $service)
                                            <button
                                                type="button"
                                                @click="openServicePicker = false"
                                                wire:click="selectService('{{ $service['id'] }}')"
                                                class="w-full rounded-md border border-gray-200 bg-white px-3 py-2 text-left text-sm transition-colors hover:border-blue-300 hover:bg-blue-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 dark:hover:border-blue-400 dark:hover:bg-gray-700"
                                            >
                                                <div class="font-medium text-gray-900 dark:text-gray-100">
                                                    {{ ($service['code'] ?? '') }} — {{ $service['name'] ?? __('encounters.service') }}
                                                </div>
                                                @php
                                                    $serviceCategoryKey = 'encounters.referral_category.' . strtolower((string) ($service['category'] ?? ''));
                                                @endphp

                                                @if (\Illuminate\Support\Facades\Lang::has($serviceCategoryKey))
                                                    <div class="text-xs text-gray-500 dark:text-gray-400">
                                                        {{ __($serviceCategoryKey) }}
                                                    </div>

                                                @endif
                                            </button>

                                        @endforeach
                                    </div>

                                @elseif ($isServiceSearched)
                                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-4 text-center text-sm text-gray-500 md:col-span-2 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                                        {{ __('encounters.referral_drawer.services_not_found') }}
                                    </div>

                                @endif
                            @endif
                        </div>
                    </div>
                </div>
                <div class="flex items-center">
                    <button
                        type="button"
                        @click="
                            openServiceCatalog = true;
                            openServicePicker = false;
                        "
                        class="inline-flex cursor-pointer items-center gap-2 text-sm font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400"
                    >
                        <span class="[&>svg]:h-full [&>svg]:w-full flex h-5 w-5 shrink-0 items-center justify-center">
                            @icon('book-open')
                        </span>
                        {{ __('dictionaries.service_catalog.choose_from_catalog') }}
                    </button>
                </div>
                <div class="form-group group">
                    <div class="flex max-w-64 flex-nowrap! items-end gap-4">
                        <div class="relative min-w-0 flex-1">
                            <input
                                type="number"
                                id="encounterReferralQuantity"
                                min="0.01"
                                step="any"
                                class="peer input w-full"
                                wire:model="form.quantity"
                            />
                            <label
                                for="encounterReferralQuantity"
                                class="label required border-0!"
                            >{{ __('care-plan.quantity') }}</label>
                        </div>
                        <select
                            id="encounterReferralQuantityUnit"
                            @if ($referralPrototypeEnabled)
                                wire:model="form.quantityCode"
                            @elseif ($hasQuantityUnits)
                                wire:model.live="form.quantityCode"
                            @else
                                disabled
                            @endif
                            class="input-select w-28! shrink-0"
                            aria-label="{{ __('encounters.referral_layout.quantity_unit') }}"
                        >
                            @foreach ($quantityUnits as $code => $label)
                                <option value="{{ $code }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-input-error for="form.quantity" /><x-input-error
                        for="form.quantityCode"
                    />
                </div>
                <div class="hidden md:block" aria-hidden="true"></div>
                <div class="form-group group">
                    <select
                        id="encounterReferralCategory"
                        class="input-select peer w-full"
                        wire:model.live="form.category"
                        @disabled($form->performer !== '')
                    >
                        @if ($form->serviceType === ResourceType::SERVICE_GROUP->value)
                            <option value="">{{ __('forms.select') }}</option>
                        @endif
                        @foreach (__('encounters.referral_category') as $code => $label)
                            <option value="{{ match ($code) { 'transfer' => 'transfer_of_care', 'counseling' => 'counselling', default => $code } }}">
                                {{ $label }}
                            </option>
                        @endforeach
                    </select>
                    <label
                        for="encounterReferralCategory"
                        class="label required border-0!"
                    >{{ __('forms.category') }}</label>
                    <x-input-error for="form.category" />
                </div>
                <div class="form-group group">
                    <select
                        id="encounterReferralPriority"
                        class="input-select peer w-full"
                        wire:model="form.priority"
                    >
                        @foreach ($form->priorityOptions() as $code => $description)
                            <option value="{{ $code }}">{{ $description }}</option>
                        @endforeach
                    </select>
                    <label
                        for="encounterReferralPriority"
                        class="label required border-0!"
                    >{{ __('encounters.priority') }}</label>
                    <x-input-error for="form.priority" />
                </div>
            </div>
        </fieldset>

        <fieldset @disabled($formDisabled) class="fieldset-card p-4 sm:p-6">
            <legend class="legend">{{ __('encounters.referral_layout.additional_information') }}</legend>
            <div class="form-row-2 [&>.form-group]:mb-0! mt-4 mb-0!">
                <div class="form-group group">
                    <select id="encounterReferralPeriodMode" class="input-select peer w-full">
                        <option>{{ __('encounters.referral_layout.period') }}</option>
                    </select>
                    <label
                        for="encounterReferralPeriodMode"
                        class="label border-0! whitespace-nowrap"
                    >{{ __('encounters.referral_layout.occurrence') }}</label>
                </div>
                <div class="form-group group">
                    <div class="datepicker-wrapper">
                        <input
                            type="text"
                            id="encounterReferralPeriod"
                            data-referral-date-range
                            class="daterangepicker-uk with-leading-icon peer input w-full"
                            :value="[$wire.form.startedAt, $wire.form.endedAt]
                                .filter(Boolean)
                                .join(' — ')"
                            @date-range-change="setPeriod($event.detail.from, $event.detail.to)"
                            autocomplete="off"
                            placeholder=" "
                        />
                        <label
                            for="encounterReferralPeriod"
                            class="wrapped-label required border-0!"
                        >{{ __('referrals.period') }}</label>
                    </div>
                    <x-input-error for="form.startedAt" /><x-input-error
                        for="form.endedAt"
                    />
                </div>
                <div class="form-group group">
                    <x-forms.time
                        id="encounterReferralStartTime"
                        wire:model="form.startTime"
                        placeholder=" "
                        :label="__('referrals.period_fields.start_time')"
                        :error="'form.startTime'"
                    />
                </div>
                <div class="form-group group">
                    <x-forms.time
                        id="encounterReferralEndTime"
                        wire:model="form.endTime"
                        placeholder=" "
                        :label="__('referrals.period_fields.end_time')"
                        :error="'form.endTime'"
                    />
                </div>
                <div class="form-group group">
                    <div class="relative" x-data="{ open: false }" @click.away="open = false">
                        <div @click="open = ! open">
                            <button
                                type="button"
                                id="encounterReferralProgram"
                                class="input-select peer relative w-full text-left"
                                aria-haspopup="menu"
                                :aria-expanded="open"
                                aria-controls="encounterReferralProgramOptions"
                                @keydown.escape.prevent.stop="open = false"
                            >
                                <span
                                    class="block truncate"
                                    x-text="selectedProgram?.name ?? @js(__('encounters.referral_drawer.not_selected'))"
                                ></span>
                                <span class="pointer-events-none absolute top-3 right-2 h-4 w-4" aria-hidden="true">
                                    @icon('chevron-down', 'h-4 w-4 text-gray-500')
                                </span>
                            </button>
                            <label
                                for="encounterReferralProgram"
                                class="label border-0!"
                            >{{ __('care-plan.program') }}</label>
                        </div>
                        <div
                            x-show="open"
                            x-cloak
                            x-transition:enter="transition ease-out duration-200"
                            x-transition:enter-start="transform opacity-0 scale-95"
                            x-transition:enter-end="transform opacity-100 scale-100"
                            x-transition:leave="transition ease-in duration-75"
                            x-transition:leave-start="transform opacity-100 scale-100"
                            x-transition:leave-end="transform opacity-0 scale-95"
                            @click="open = false"
                            class="absolute left-0 z-50 mt-2 w-full origin-top-left rounded-md border border-gray-200 dark:border-gray-600"
                        >
                            <div class="rounded-md bg-white py-1 dark:bg-gray-800">
                                <ul
                                    id="encounterReferralProgramOptions"
                                    x-effect="$el.closest('.form-group').style.zIndex = open ? '30' : ''"
                                    role="menu"
                                    aria-label="{{ __('care-plan.program') }}"
                                    @keydown.escape.prevent.stop="open = false"
                                >
                                    <li role="none">
                                        <button
                                            type="button"
                                            role="menuitemradio"
                                            data-program-option=""
                                            :aria-checked="! $wire.form.programId"
                                            @click="selectProgram('')"
                                            class="w-full cursor-pointer px-2 py-1 text-left text-sm text-gray-500 dark:text-gray-300"
                                        >
                                            {{ __('encounters.referral_drawer.not_selected') }}
                                        </button>
                                    </li>
                                    @foreach ($referralPrograms as $program)
                                        <li
                                            role="none"
                                            class="flex items-start gap-1 px-1 hover:bg-gray-50 dark:hover:bg-gray-700"
                                        >
                                            <button
                                                type="button"
                                                role="menuitem"
                                                data-program-help="{{ $program['id'] }}"
                                                @click="toggleProgramInfo(@js($program['id']))"
                                                :aria-expanded="showProgramInfo && programInfoId === @js($program['id'])"
                                                aria-controls="encounterReferralProgramInfo"
                                                aria-label="{{ __('encounters.referral_layout.program_help') }}: {{ $program['name'] }}"
                                                class="mt-0.5 shrink-0 cursor-pointer rounded p-1 text-gray-500 hover:text-blue-600 focus-visible:ring-2 focus-visible:ring-blue-500 dark:text-gray-300 dark:hover:text-blue-400"
                                            >
                                                @icon('question-mark-circle', 'h-4 w-4')
                                            </button>
                                            <button
                                                type="button"
                                                role="menuitemradio"
                                                data-program-option="{{ $program['id'] }}"
                                                :aria-checked="$wire.form.programId === @js($program['id'])"
                                                @click="selectProgram(@js($program['id']))"
                                                class="min-w-0 flex-1 cursor-pointer py-1 pr-2 text-left text-sm text-gray-500 dark:text-gray-300"
                                            >
                                                {{ $program['name'] }}
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    </div>
                    <x-input-error for="form.programId" />
                </div>
                <div class="hidden md:block" aria-hidden="true"></div>
                <fieldset
                    id="encounterReferralProgramInfo"
                    x-show="showProgramInfo && infoProgram"
                    x-cloak
                    class="fieldset-card p-4 md:col-span-2"
                >
                    <legend class="legend" x-text="infoProgram?.name"></legend>
                    <p class="text-sm text-gray-500 dark:text-gray-300">
                        {{ __('dictionaries.service_programs.care_plan_required') }}:
                        <span x-text="infoProgram?.medical_program_settings?.care_plan_required === true ? @js(__('forms.yes')) : infoProgram?.medical_program_settings?.care_plan_required === false ? @js(__('forms.no')) : @js(__('encounters.referral_layout.not_specified'))"></span>
                    </p>
                    <p x-show="infoProgram?.is_demo" class="mt-2 text-sm text-gray-500 dark:text-gray-300">
                        {{ __('encounters.referral_layout.test_program_hint') }}
                    </p>
                </fieldset>
                <div class="form-group group">
                    <input
                        id="encounterReferralRequester"
                        type="text"
                        class="peer input w-full"
                        value="{{ auth()->user()?->activeDoctorEmployee()?->fullName ?: auth()->user()?->party?->fullName ?: '—' }}"
                        readonly
                    />
                    <label
                        for="encounterReferralRequester"
                        class="label border-0!"
                    >{{ __('encounters.referral_layout.doctor') }}</label>
                </div>
                <div class="form-group group">
                    <input
                        id="encounterReferralRequesterOrganization"
                        type="text"
                        class="peer input w-full"
                        value="{{ legalEntity()->name }}"
                        readonly
                    />
                    <label
                        for="encounterReferralRequesterOrganization"
                        class="label border-0!"
                    >{{ __('encounters.referral_layout.provider') }}</label>
                </div>
                @if ($form->performer !== '')
                    <div class="form-group group md:col-span-2">
                        <input
                            type="text"
                            id="encounterReferralPerformer"
                            class="peer input w-full"
                            value="{{ $performerName }}"
                            readonly
                        />
                        <label
                            for="encounterReferralPerformer"
                            class="label required border-0!"
                        >{{ __('encounters.referral_destination') }}</label>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('encounters.referral_destination_from_discharge') }}
                        </p>
                    </div>
                    <div class="form-group group">
                        <select
                            id="encounterReferralLocation"
                            class="input-select peer w-full"
                            wire:model="form.locationReference"
                        >
                            <option value="">{{ __('encounters.referral_select_division') }}</option>

                            @foreach ($divisions as $division)
                                <option value="{{ $division['uuid'] }}">{{ $division['name'] }}</option>

                            @endforeach
                        </select>
                        <label
                            for="encounterReferralLocation"
                            class="label required border-0!"
                        >{{ __('encounters.referral_performer_division') }}</label>
                        <x-input-error for="form.locationReference" />
                    </div>
                @endif

                @if ($form->performer !== '' || $form->isHospitalization())
                    <div class="form-group group">
                        <select
                            id="encounterReferralPerformerType"
                            class="input-select peer w-full"
                            wire:model="form.performerType"
                        >
                            <option value="">{{ __('encounters.referral_not_selected') }}</option>

                            @foreach ($this->specialities as $code => $label)
                                <option value="{{ $code }}">
                                    {{ $label }}
                                </option>

                            @endforeach
                        </select>
                        <label
                            for="encounterReferralPerformerType"
                            @class(['label border-0!', 'required' => $form->isHospitalization()])
                        >{{ __('encounters.referral_performer_speciality') }}</label>
                        <x-input-error for="form.performerType" />
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ $form->isHospitalization() ? __('referrals.hospitalization_speciality_help') : __('encounters.referral_recipient_speciality_help') }}
                        </p>
                    </div>
                @endif

                @unless ($referralPrototypeEnabled)
                    <div class="form-group group md:col-span-2">
                        <select
                            id="encounterReferralInformWith"
                            class="input-select peer w-full"
                            wire:model="form.informWith"
                        >
                            <option value="">{{ __('encounters.referral_layout.without_notification') }}</option>
                            @foreach ($authMethods as $method)
                                <option value="{{ $method['uuid'] }}">{{ $method['label'] }}</option>
                            @endforeach
                        </select>
                        <label for="encounterReferralInformWith" class="label border-0!">
                            {{ __('referrals.inform_patient') }}
                        </label>
                        <x-input-error for="form.informWith" />
                    </div>
                @endunless

                <div class="form-group group md:col-span-2">
                    <label
                        for="encounterReferralNote"
                        class="label-secondary"
                    >{{ __('encounters.referral_layout.doctor_notes') }}</label>
                    <textarea
                        id="encounterReferralNote"
                        class="textarea min-h-32 bg-gray-50! dark:bg-gray-900/40!"
                        wire:model="form.note"
                        placeholder="{{ __('encounters.referral_layout.comment_placeholder') }}"
                    ></textarea>
                </div>
                <div class="form-group group md:col-span-2">
                    <label
                        for="encounterReferralPatientInstruction"
                        class="label-secondary"
                    >{{ __('encounters.referral_layout.patient_notes') }}</label>
                    <textarea
                        id="encounterReferralPatientInstruction"
                        class="textarea min-h-32 bg-gray-50! dark:bg-gray-900/40!"
                        wire:model="form.patientInstruction"
                        placeholder="{{ __('encounters.referral_layout.comment_placeholder') }}"
                    ></textarea>
                </div>
            </div>
        </fieldset>

        @foreach (['reasonReference' => 'reason_records', 'supportingInfo' => 'supporting_records'] as $field => $title)
            @php
                $selectedReferences = collect($form->{$field});
                if (!$referralPrototypeEnabled && !$hasReferenceSearch && $selectedReferences->isEmpty()) {
                    continue;
                }
                $referenceGroups = [
                    ($field === 'reasonReference' ? 'reason' : 'supporting') => [
                        'records' => $selectedReferences,
                        'label' => $field === 'reasonReference' ? 'add_reason_records' : 'add_supporting_records',
                        'preset' => '',
                    ],
                ];
            @endphp
            <fieldset @disabled($formDisabled) class="fieldset-card p-4 sm:p-6" data-reference-field="{{ $field }}">
                <legend class="legend">{{ __('encounters.referral_layout.'.$title) }}</legend>
                <div class="mt-2 space-y-6">
                    @foreach ($referenceGroups as $referenceGroup => $group)
                        <div>
                            @include('livewire.encounter-package.parts.referral-reference-table', ['references' => $group['records']])
                            @if ($referralPrototypeEnabled || $hasReferenceSearch)
                                <button
                                    type="button"
                                    class="item-add flex! w-fit text-left"
                                    data-reference-add="{{ $referenceGroup }}"
                                    @click="selectReferenceField(@js($field), @js($group['preset']))"
                                    @unless ($referralPrototypeEnabled) wire:click="loadReferralReferenceOptions('{{ $field }}')" @endunless
                                >
                                    {{ __('encounters.referral_layout.'.$group['label']) }}
                                </button>
                            @endif
                        </div>
                    @endforeach
                    <x-input-error for="form.{{ $field }}" />
                </div>
            </fieldset>
        @endforeach
        <div class="flex flex-wrap items-center justify-start gap-3">
            @if ($referralPrototypeEnabled)
                <button
                    type="button"
                    class="button-primary-outline-red px-4 py-2 text-sm"
                    @click="if (discardFormDraft()) window.location.assign(@js($encounterReturnUrl))"
                >
                    {{ __('forms.delete') }}
                </button>
            @else
                <a href="{{ $encounterReturnUrl }}" class="button-primary-outline-red px-4 py-2 text-sm">
                    {{ __('forms.cancel') }}
                </a>
            @endif
            @if (!$formDisabled)
                <button
                    type="button"
                    class="button-primary-outline inline-flex items-center gap-2 px-4 py-2 text-sm"
                    @if ($referralPrototypeEnabled)
                        @click="$dispatch('referral-prototype-save', prototypePayload())"
                    @else
                        wire:click="save"
                    @endif
                    wire:loading.attr="disabled"
                    @unless ($referralPrototypeEnabled)
                        :disabled="selectedProgram?.is_demo === true"
                    @endunless
                    wire:target="save,prequalify,prepareSignature,sign"
                >
                    <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h12l4 4v12a2 2 0 0 1-2 2Z" />
                        <path d="M17 21v-8H7v8M7 3v5h8" />
                    </svg>
                    {{ __('forms.save') }}
                </button>
                @if (isset($serviceRequestId) && !$referralPrototypeEnabled)
                    <button
                        type="button"
                        class="button-primary-outline px-4 py-2 text-sm"
                        wire:click="prequalify"
                        wire:loading.attr="disabled"
                        wire:target="save,prequalify,prepareSignature,sign"
                    >
                        {{ __('referrals.prequalify') }}
                    </button>
                @endif
                <button
                    type="submit"
                    class="button-primary px-4 py-2 text-sm"
                    wire:loading.attr="disabled"
                    @unless ($referralPrototypeEnabled)
                        :disabled="selectedProgram?.is_demo === true"
                    @endunless
                    wire:target="save,prequalify,prepareSignature,sign"
                >
                    {{ __('encounters.referral_layout.create') }}
                </button>
            @endif
            @if ($referralPrototypeEnabled)
                <span
                    x-show="prototypeSaved"
                    x-cloak
                    role="status"
                    class="text-sm text-gray-500 dark:text-gray-300"
                >{{ __('encounters.referral_layout.preview_saved') }}</span>
            @endif
        </div>
    </form>
    @if ($referralPrototypeEnabled || $hasReferenceSearch)
        <x-dialog-drawer
            x-model="referencePickerOpen"
            maxWidth="4/5"
            customWidth="w-full lg:w-[calc(100%-19.5rem)]"
            overlayWidth="100%"
            onCloseClick="referencePickerOpen = false"
            :stopClickPropagation="true"
            zIndex="50"
        >
            <x-slot name="header">
                <livewire:components.header :key="'encounter-referral-records-header'" />
            </x-slot>
            <x-slot name="title">{{ __('encounters.search_medical_records') }}</x-slot>
            <div
                wire:loading.class="opacity-50"
                wire:target="loadReferralReferenceOptions,searchReferralReferenceOptions,loadMoreReferralReferenceOptions,loadMoreReferralEpisodeOptions,addReferralReference"
            >
                <div x-show="referenceField === 'reasonReference'">
                    <x-encounter.medical-record-picker
                        :records="array_filter($encounterReferralReferenceOptions ?? [], static fn(array $record): bool => in_array($record['type'], ['condition', 'observation'], true))"
                        :recordTypes="array_intersect_key($referenceLabels, array_flip(['condition', 'observation']))"
                        :episodes="$encounterReferralEpisodes ?? []"
                        :loadMoreEpisodesAction="$referralPrototypeEnabled ? '' : 'loadMoreReferralEpisodeOptions'"
                        :episodesHasMore="!$referralPrototypeEnabled && ($encounterReferralEpisodesHasMore ?? false)"
                        :withEpisodeFilter="true"
                        :showTypeColumn="true"
                        :showQuery="true"
                        :searchAction="$referralPrototypeEnabled ? '' : 'searchReferralReferenceOptions'"
                        :recordsModel="$referralPrototypeEnabled ? '' : 'encounterReferralReferenceOptions'"
                        :loadMoreAction="$referralPrototypeEnabled ? '' : 'loadMoreReferralReferenceOptions'"
                        :hasMore="!$referralPrototypeEnabled && ($encounterReferralReferenceHasMore ?? false)"
                        selectionIcon="plus-circle"
                        selection-event="encounter-referral-reason-record-selected"
                        is-added-check="isReasonReferenceAdded"
                        data-selection-scope="reasonReference"
                        x-effect="
                            if (referencePickerOpen && prototypeEnabled) {
                                recordType = referencePresetType;
                                episodeId = '';
                            }
                        "
                    />
                </div>
                <div x-show="referenceField === 'supportingInfo'">
                    <x-encounter.medical-record-picker
                        :records="array_values($encounterReferralReferenceOptions ?? [])"
                        :recordTypes="['condition' => $referenceLabels['condition'], 'episode' => $referenceLabels['episode'], 'observation' => $referenceLabels['observation'], 'diagnostic_report' => $referenceLabels['diagnostic_report']]"
                        :episodes="$encounterReferralEpisodes ?? []"
                        :loadMoreEpisodesAction="$referralPrototypeEnabled ? '' : 'loadMoreReferralEpisodeOptions'"
                        :episodesHasMore="!$referralPrototypeEnabled && ($encounterReferralEpisodesHasMore ?? false)"
                        :withEpisodeFilter="true"
                        :showTypeColumn="true"
                        :showQuery="true"
                        :searchAction="$referralPrototypeEnabled ? '' : 'searchReferralReferenceOptions'"
                        :recordsModel="$referralPrototypeEnabled ? '' : 'encounterReferralReferenceOptions'"
                        :loadMoreAction="$referralPrototypeEnabled ? '' : 'loadMoreReferralReferenceOptions'"
                        :hasMore="!$referralPrototypeEnabled && ($encounterReferralReferenceHasMore ?? false)"
                        selectionIcon="plus-circle"
                        selection-event="encounter-referral-supporting-record-selected"
                        is-added-check="isSupportingReferenceAdded"
                        data-selection-scope="supportingInfo"
                        x-effect="
                            if (referencePickerOpen && prototypeEnabled) {
                                recordType = referencePresetType;
                                episodeId = '';
                            }
                        "
                    />
                </div>
            </div>
            <button type="button" @click="referencePickerOpen = false" class="button-minor mt-6">
                {{ __('forms.cancel') }}
            </button>
        </x-dialog-drawer>
    @endif
    <x-dialog-drawer
        x-model="openServiceCatalog"
        x-bind:aria-hidden="! openServiceCatalog"
        onCloseClick="openServiceCatalog = false"
        maxWidth="4/5"
        customWidth="w-full lg:w-[calc(100%-19.5rem)]"
        overlayWidth="100%"
        :stopClickPropagation="true"
        zIndex="50"
    >
        <x-slot name="header">
            <livewire:components.header :key="'encounter-referral-catalog-header'" />
        </x-slot>
        <div data-referral-service-catalog>
            <livewire:dictionary.service-catalog
                lazy
                :legal-entity="legalEntity()"
                :selection-mode="true"
                :request-allowed-only="true"
                :allow-group-selection="true"
                :show-all-search-filters="true"
                selection-event="encounter-referral-service-selected"
                :key="'encounter-referral-service-catalog'"
            />
        </div>

        <div class="mt-8">
            <button type="button" @click="openServiceCatalog = false" class="button-minor">
                {{ __('forms.cancel') }}
            </button>
        </div>
    </x-dialog-drawer>
</div>
