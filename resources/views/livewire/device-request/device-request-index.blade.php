@use(App\Models\MedicalEvents\Sql\DeviceRequestRequest)
@use(App\Enums\Person\DeviceRequestStatus)

<x-layouts.patient
    :personId="$isPatientFixed ? $person?->id : null"
    :patientFullName="$person?->fullName ?? __('device-requests.labels.registry')"
    :title="__('device-requests.labels.registry') . ($isPatientFixed && $person ? ' - ' . $person->fullName : '')"
    :hideNavigation="!$isPatientFixed"
    :showLegacyMessages="false"
    activeTab="device-requests"
>
    <x-slot name="headerActions">
        @if ($person)
            @can('create', DeviceRequestRequest::class)
                <x-buttons.create :href="route('persons.device-requests.create', ['legalEntity' => $legalEntity, 'person' => $person])">
                    {{ __('device-requests.labels.create') }}
                </x-buttons.create>
            @endcan
        @endif
    </x-slot>

    <div
        class="section-form shift-content max-w-screen-xl space-y-6 px-3.5 pt-4 pb-12"
    >
        <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

        @if ($errors->any())
            <div role="alert" class="rounded-lg bg-red-50 p-4 text-sm text-red-800 dark:bg-gray-800 dark:text-red-400">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        @if (!$isPatientFixed)
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ __('device-requests.labels.patient_required_hint') }}
            </p>
            @if ($person)
                <div class="fieldset-card flex flex-wrap items-center gap-3 p-4">
                    <span class="font-medium text-gray-900 dark:text-white">
                        {{ __('device-requests.labels.patient') }}: {{ $person->fullName }}
                    </span>
                    <button type="button" wire:click="clearPatient" class="button-minor">
                        {{ __('device-requests.labels.change_patient') }}
                    </button>
                    <a
                        class="button-primary-outline"
                        href="{{ route('persons.device-requests', ['legalEntity' => $legalEntity, 'person' => $person]) }}"
                    >
                        {{ __('device-requests.labels.patient_card') }}
                    </a>
                </div>
            @else
                <form wire:submit="searchPatients" autocomplete="off" class="space-y-6">
                    <div class="flex items-center gap-2 font-semibold text-gray-900 dark:text-white">
                        @icon('search-outline', 'w-4.5 h-4.5')
                        <span>{{ __('device-requests.labels.find_patient') }}</span>
                    </div>
                    <div class="form-row-3">
                        <div class="form-group group">
                            <input
                                id="device-request-patient-search"
                                type="text"
                                wire:model="filters.patientSearch"
                                class="input peer @error('filters.patientSearch') input-error @enderror"
                                placeholder=" "
                                autocomplete="off"
                            />
                            <label
                                for="device-request-patient-search"
                                class="label"
                            >{{ __('device-requests.labels.patient_surname') }}</label>
                            <x-input-error for="filters.patientSearch" />
                        </div>
                    </div>
                    <button
                        type="submit"
                        class="button-primary gap-2"
                        wire:loading.attr="disabled"
                        wire:target="searchPatients"
                    >
                        @icon('search', 'w-4 h-4')
                        {{ __('device-requests.labels.find_patient') }}
                    </button>
                </form>
                @if ($patients)
                    <div class="flex flex-wrap gap-2">
                        @foreach ($patients as $patient)
                            <button
                                type="button"
                                wire:key="patient-{{ $patient['id'] }}"
                                wire:click="openPatient({{ $patient['id'] }})"
                                wire:loading.attr="disabled"
                                wire:target="openPatient"
                                class="button-minor text-left"
                            >
                                {{ $patient['name'] }}
                            </button>
                        @endforeach
                    </div>
                @else
                    <x-nothing-found />
                @endif
            @endif
        @endif

        @if ($person)
            @if ($this->drafts)
                <section class="fieldset-card space-y-3 p-4">
                    <h2 class="font-semibold text-gray-900 dark:text-white">
                        {{ __('device-requests.labels.drafts') }}
                    </h2>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($this->drafts as $draft)
                            <a
                                class="button-minor gap-2"
                                href="{{ route('persons.device-requests.edit', ['legalEntity' => $legalEntity, 'person' => $person, 'deviceRequest' => $draft['uuid']]) }}"
                            >
                                @icon('edit', 'w-4 h-4')
                                {{ $draft['device'] }} · {{ $draft['updatedAt'] }} - {{ __('device-requests.labels.open_draft') }}
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif

            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ __('device-requests.labels.patient_results_hint') }}
            </p>
            <form wire:submit="search" autocomplete="off" class="space-y-6">
                <div class="flex items-center gap-2 font-semibold text-gray-900 dark:text-white">
                    @icon('search-outline', 'w-4.5 h-4.5')
                    <span>{{ __('device-requests.labels.search') }}</span>
                </div>
                <div class="form-row-3">
                    <div class="form-group group">
                        <input
                            id="device-request-entity"
                            class="input peer @error('filters.requesterEntitySearch') input-error @enderror"
                            wire:model="filters.requesterEntitySearch"
                            list="device-request-entities"
                            placeholder=" "
                            autocomplete="off"
                        />
                        <label
                            for="device-request-entity"
                            class="label"
                        >{{ __('device-requests.labels.requester_entity') }}</label>
                        <datalist id="device-request-entities">
                            @foreach ($this->legalEntityOptions as $entity)
                                <option value="{{ $entity['name'] }}" label="{{ $entity['uuid'] }}"></option>
                            @endforeach
                        </datalist>
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('device-requests.labels.entity_search_hint') }}
                        </p>
                        <x-input-error for="filters.requesterEntitySearch" />
                    </div>
                    @foreach (['requester' => __('device-requests.labels.doctor'), 'code' => __('device-requests.labels.device_code')] as $key => $label)
                        <div class="form-group group">
                            <input
                                id="device-request-filter-{{ $key }}"
                                class="input peer"
                                wire:model="filters.parameters.{{ $key }}"
                                placeholder=" "
                                autocomplete="off"
                            />
                            <label for="device-request-filter-{{ $key }}" class="label">{{ $label }}</label>
                            <x-input-error for="filters.parameters.{{ $key }}" />
                        </div>
                    @endforeach
                    <div class="form-group group">
                        <select
                            id="device-request-status"
                            wire:model="filters.parameters.status"
                            class="input-select peer"
                        >
                            <option value="">{{ __('device-requests.labels.all') }}</option>
                            @foreach (['active' => __('device-requests.labels.active'), 'completed' => __('device-requests.labels.completed'), 'revoked' => __('device-requests.labels.revoked'), 'entered-in-error' => __('device-requests.labels.entered_in_error')] as $code => $label)
                                <option value="{{ $code }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <label
                            for="device-request-status"
                            class="label"
                        >{{ __('device-requests.labels.status') }}</label>
                    </div>
                </div>
                <details>
                    <summary class="button-minor [&::-webkit-details-marker]:hidden inline-flex w-fit cursor-pointer list-none items-center gap-2">
                        @icon('adjustments', 'w-4 h-4')
                        {{ __('device-requests.labels.additional_filters') }}
                    </summary>
                    <div class="form-row-3 mt-6">
                        @foreach (['code_reference' => 'device_model', 'context_episode_id' => 'episode', 'encounter' => 'encounter', 'program' => 'program', 'based_on' => 'based_on', 'priority' => 'priority', 'performer' => 'performer'] as $key => $label)
                            <div class="form-group group">
                                <input
                                    id="device-request-filter-{{ $key }}"
                                    class="input peer"
                                    wire:model="filters.parameters.{{ $key }}"
                                    placeholder=" "
                                    autocomplete="off"
                                />
                                <label
                                    for="device-request-filter-{{ $key }}"
                                    class="label"
                                >{{ __('device-requests.labels.'.$label) }}</label>
                                <x-input-error for="filters.parameters.{{ $key }}" />
                            </div>
                        @endforeach
                        @foreach (['authored_on' => 'created_at', 'occurrence_period_start' => 'period_start', 'occurrence_period_end' => 'period_end'] as $key => $label)
                            @foreach (['from', 'to'] as $bound)
                                <div class="form-group group">
                                    <input
                                        id="device-request-filter-{{ $key }}-{{ $bound }}"
                                        type="datetime-local"
                                        class="input peer"
                                        wire:model="filters.parameters.{{ $key }}_{{ $bound }}"
                                    />
                                    <label for="device-request-filter-{{ $key }}-{{ $bound }}" class="label">
                                        {{ __('device-requests.labels.'.$label) }} - {{ __('device-requests.labels.'.$bound) }}
                                    </label>
                                    <x-input-error for="filters.parameters.{{ $key }}_{{ $bound }}" />
                                </div>
                            @endforeach
                        @endforeach
                    </div>
                </details>
                <div class="mb-9 flex flex-col gap-2 sm:flex-row">
                    <button
                        type="submit"
                        class="button-primary gap-2"
                        wire:loading.attr="disabled"
                        wire:target="search,resetFilters"
                    >
                        @icon('search', 'w-4 h-4')
                        {{ __('device-requests.labels.search') }}
                    </button>
                    <button
                        type="button"
                        wire:click="resetFilters"
                        wire:loading.attr="disabled"
                        wire:target="search,resetFilters"
                        class="button-primary-outline-red"
                    >
                        {{ __('forms.reset_all_filters') }}
                    </button>
                </div>
            </form>

            @if ($requests)
                <x-tables.index
                    :columns="[
                        ['label' => __('device-requests.labels.number'), 'class' => 'w-[15%]'],
                        ['label' => __('device-requests.labels.device'), 'class' => 'w-[24%]'],
                        ['label' => __('device-requests.labels.status'), 'class' => 'w-[12%]'],
                        ['label' => __('device-requests.labels.quantity'), 'class' => 'w-[8%]'],
                        ['label' => __('device-requests.labels.program_short'), 'class' => 'w-[10%]'],
                        ['label' => __('device-requests.labels.doctor'), 'class' => 'w-[11%]'],
                        ['label' => __('device-requests.labels.requester_entity'), 'class' => 'w-[12%]'],
                        ['label' => __('forms.action'), 'class' => 'w-[8%] text-center'],
                    ]"
                    class="overflow-x-auto"
                >
                    @foreach ($requests as $record)
                        <tr wire:key="request-{{ $record['id'] }}">
                            <td>{{ $record['requisition'] ?? '-' }}</td>
                            <td class="index-table-td-primary">
                                {{ data_get($record, 'code_reference.display_value', data_get($record, 'code.coding.0.display', data_get($record, 'code.coding.0.code', '-'))) }}
                            </td>
                            <td>
                                <span class="{{ DeviceRequestStatus::colorFor($record['status']) }} inline-flex items-center justify-center text-center whitespace-normal">
                                    {{ DeviceRequestStatus::labelFor($record['status']) }}
                                </span>
                            </td>
                            <td>
                                {{ data_get($record, 'quantity.value', '-') }} {{ data_get($record, 'quantity.unit', data_get($record, 'quantity.code')) }}
                            </td>
                            <td>{{ data_get($record, 'program.display_value', '-') }}</td>
                            <td>{{ data_get($record, 'requester.display_value', '-') }}</td>
                            <td>{{ data_get($record, 'requester_legal_entity.display_value', '-') }}</td>
                            <td class="index-table-td-actions">
                                <a
                                    href="{{ route('persons.device-requests.view', ['legalEntity' => $legalEntity, 'person' => $person, 'deviceRequest' => $record['id']]) }}"
                                    class="hover:text-primary"
                                    aria-label="{{ __('device-requests.labels.details') }}"
                                    title="{{ __('device-requests.labels.details') }}"
                                >
                                    @icon('eye', 'svg-hover-action w-6 h-6 text-gray-800 dark:text-gray-300')
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </x-tables.index>
            @else
                <x-nothing-found />
            @endif

            <div class="flex flex-wrap items-center gap-3 text-sm text-gray-600 dark:text-gray-400">
                <button
                    type="button"
                    wire:click="goToPage({{ $page - 1 }})"
                    class="button-minor gap-2"
                    @disabled($page <= 1)
                >
                    @icon('arrow-left', 'w-4 h-4')
                    {{ __('device-requests.labels.previous') }}
                </button>
                <span>{{ $page }} / {{ $totalPages }}</span>
                <button
                    type="button"
                    wire:click="goToPage({{ $page + 1 }})"
                    class="button-minor gap-2"
                    @disabled($page >= $totalPages)
                >
                    {{ __('device-requests.labels.next') }}
                    @icon('arrow-right', 'w-4 h-4')
                </button>
            </div>
        @endif
    </div>
</x-layouts.patient>
