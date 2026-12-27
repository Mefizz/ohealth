@use(App\Enums\Person\DeviceRequestStatus)
@use(App\Models\MedicalEvents\Sql\DeviceRequestRequest)

<x-layouts.patient
    :personId="$personId"
    :patientFullName="$this->person->fullName"
    :hideNavigation="true"
    :showLegacyMessages="false"
    :title="__('device-requests.patient.request').' '.($details['requisition'] ?? '')"
>
    <x-slot name="titleMarker">
        <x-ehealth-marker scope="mixed" />
    </x-slot>
    <x-slot name="headerActions"></x-slot>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <div
        class="shift-content max-w-6xl p-4"
        x-data="{ deviceCatalog: $wire.entangle('showDeviceCatalog') }"
    >
        @if ($details)
            <fieldset class="fieldset rounded-2xl shadow-none">
                <legend class="legend">{{ __('device-requests.patient.general') }}</legend>
                <div class="form-row-2">
                    <x-device-request-field
                        :label="__('forms.status.label')"
                        :value="$this->status?->label() ?? $details['status']"
                    />
                    <x-device-request-field :label="__('device-requests.patient.status_reason')">
                        <x-device-request-value :value="$details['status_reason'] ?? '-'" />
                    </x-device-request-field>
                    <x-device-request-field
                        :label="__('device-requests.labels.number')"
                        :value="$details['requisition'] ?? '-'"
                    />
                </div>
            </fieldset>
            <fieldset class="fieldset rounded-2xl shadow-none">
                <legend class="legend">{{ __('device-requests.patient.device_info') }}</legend>
                <div class="form-row-2">
                    <div class="flex items-end gap-3">
                        <x-device-request-field
                            class="flex-1"
                            :label="__('device-requests.labels.device')"
                            :value="data_get($details, 'code_reference.display_value') ?? data_get($details, 'code.text') ?? data_get($details, 'code.coding.0.display') ?? data_get($details, 'code.coding.0.code', '-')"
                        />
                        <button
                            type="button"
                            class="record-inner-action-btn mb-2 rounded p-2"
                            @click="$wire.set('showDeviceCatalog', true)"
                            aria-label="{{ __('device-requests.patient.catalog') }}"
                            aria-haspopup="dialog"
                        >
                            @icon('question-mark-circle', 'w-5 h-5')
                        </button>
                    </div>
                    <x-device-request-field
                        :label="__('device-requests.labels.quantity')"
                        :value="data_get($details, 'quantity.value')"
                    />
                </div>
                <h3 class="mb-5 font-semibold text-gray-900 dark:text-gray-100">
                    {{ __('device-requests.characteristics') }}
                </h3>
                <div class="form-row-2">
                    @forelse ($details['parameter'] ?? [] as $parameter)
                        <x-device-request-field :label="data_get($parameter, 'code.text') ?? data_get($parameter, 'code.coding.0.display') ?? $this->parameterNames[data_get($parameter, 'code.coding.0.code')] ?? data_get($parameter, 'code.coding.0.code', __('device-requests.labels.parameters'))">
                            <x-device-request-value :value="$parameter['value_codeable_concept'] ?? $parameter['value_quantity'] ?? $parameter['value_range'] ?? $parameter['value_boolean'] ?? $parameter['value_integer'] ?? $parameter['value_decimal'] ?? $parameter['value_string'] ?? '-'" />
                        </x-device-request-field>
                    @empty
                        <span class="text-sm text-gray-500">-</span>
                    @endforelse
                </div>
            </fieldset>
            <fieldset class="fieldset rounded-2xl shadow-none">
                <legend class="legend">{{ __('device-requests.patient.additional') }}</legend>
                <div class="form-row-2">
                    @foreach (['created_at' => 'authored_on', 'dispense_until' => 'dispense_valid_to', 'period_start' => 'occurrence_period.start', 'period_end' => 'occurrence_period.end'] as $label => $path)
                        <x-device-request-field
                            :label="__('device-requests.labels.'.$label)"
                            :value="data_get($details, $path)"
                            :date="true"
                        />
                    @endforeach
                    <x-device-request-field :label="__('device-requests.patient.reason')">
                        <x-device-request-value :value="$details['reason'] ?? '-'" />
                    </x-device-request-field>
                    <x-device-request-field
                        :label="__('device-requests.labels.entity')"
                        :value="data_get($details, 'requester_legal_entity.display_value')"
                    />
                    <x-device-request-field
                        :label="__('device-requests.labels.patient')"
                        :value="data_get($details, 'subject.display_value', $this->person->fullName)"
                    />
                    <x-device-request-field
                        :label="__('device-requests.labels.doctor')"
                        :value="data_get($details, 'requester.display_value')"
                    />
                </div>
            </fieldset>
            @if ($isActionPending)
                <p class="mb-6 text-sm text-gray-600 dark:text-gray-400" role="status" wire:poll.10s="checkAction">
                    {{ __('device-requests.messages.change_pending') }}
                </p>
            @endif
            @php
                $isActive = $this->status === DeviceRequestStatus::ACTIVE;
                $isChangeable = $this->isOwn && !$isActionPending;
            @endphp
            <div class="mb-8 flex flex-wrap items-center gap-6">
                <a
                    href="{{ route('persons.device-requests', [legalEntity(), 'person' => $personId]) }}"
                    class="button-minor"
                >
                    {{ __('forms.back') }}
                </a>
                @can('viewDispenses', DeviceRequestRequest::class)
                    <button
                        type="button"
                        wire:click="$dispatch('show-device-request-dispenses', { uuid: '{{ $deviceRequestUuid }}' })"
                        class="button-primary-outline"
                    >
                        {{ __('device-requests.patient.actions.dispenses') }}
                    </button>
                @endcan
                <button
                    type="button"
                    wire:click="$dispatch('print-device-request', { uuid: '{{ $deviceRequestUuid }}' })"
                    class="button-primary-outline flex items-center gap-2"
                >
                    @icon('printer', 'w-4 h-4')
                    {{ __('device-requests.patient.actions.print') }}
                </button>
                @can('resendSms', DeviceRequestRequest::class)
                    @if ($isActive && $phone !== '')
                        <button
                            type="button"
                            wire:click="$dispatch('resend-device-request-sms', { uuid: '{{ $deviceRequestUuid }}' })"
                            class="button-primary-outline flex items-center gap-2"
                        >
                            <span
                                class="[&>svg]:h-full [&>svg]:w-full flex h-4 w-4 shrink-0 items-center justify-center"
                                aria-hidden="true"
                            >
                                @icon('message-circle')
                            </span>
                            {{ __('device-requests.patient.actions.sms') }}
                        </button>
                    @endif
                @endcan
                @can('complete', DeviceRequestRequest::class)
                    @if ($isChangeable && $isActive && !isset($details['quantity']))
                        <button
                            type="button"
                            wire:click="$dispatch('complete-device-request', { uuid: '{{ $deviceRequestUuid }}' })"
                            wire:confirm="{{ __('device-requests.labels.complete_confirm') }}"
                            class="button-primary-outline-red"
                        >
                            {{ __('device-requests.patient.actions.complete') }}
                        </button>
                    @endif
                @endcan
                @can('markInError', DeviceRequestRequest::class)
                    @if ($isChangeable && $this->status !== DeviceRequestStatus::ENTERED_IN_ERROR)
                        <button
                            type="button"
                            wire:click="$dispatch('mark-in-error-device-request', { uuid: '{{ $deviceRequestUuid }}' })"
                            class="button-primary-outline-red"
                        >
                            {{ __('device-requests.patient.actions.mark_in_error') }}
                        </button>
                    @endif
                @endcan
                @can('revoke', DeviceRequestRequest::class)
                    @if ($isChangeable && $isActive)
                        <button
                            type="button"
                            wire:click="$dispatch('revoke-device-request', { uuid: '{{ $deviceRequestUuid }}' })"
                            class="button-primary-outline-red"
                        >
                            {{ __('device-requests.patient.actions.revoke') }}
                        </button>
                    @endif
                @endcan
            </div>

            <livewire:device-request.device-request-memo :person-id="$personId" :key="'device-request-memo-' . $personId" />
            @can('viewDispenses', DeviceRequestRequest::class)
                <livewire:device-request.device-request-dispenses
                    :person-id="$personId"
                    :key="'device-request-dispenses-' . $personId"
                />
            @endcan
            @can('complete', DeviceRequestRequest::class)
                <livewire:device-request.device-request-completion
                    :person-id="$personId"
                    :key="'device-request-completion-' . $personId"
                />
            @endcan
            @canany(['revoke', 'markInError'], DeviceRequestRequest::class)
                <livewire:device-request.device-request-cancellation
                    :person-id="$personId"
                    :key="'device-request-cancellation-' . $personId"
                />
            @endcanany

            <x-dialog-drawer
                x-model="deviceCatalog"
                maxWidth="4/5"
                topClass="top-[57px]"
                zIndex="44"
                :title="__('dictionaries.medical_device.search')"
            >
                @if ($showDeviceCatalog)
                    <h2 class="mb-4 font-semibold">{{ __('dictionaries.medical_device.page_title') }}</h2>
                    <livewire:dictionary.device-definition
                        :legal-entity="legalEntity()"
                        :medical-program-id="data_get($details, 'program.identifier.value')"
                        :classification-type-code="data_get($details, 'code.coding.0.code')"
                        :embedded="true"
                        :key="'patient-device-catalog-'.$deviceRequestUuid"
                    />
                @endif
                <button type="button" class="button-minor mt-6" @click="deviceCatalog = false">
                    {{ __('forms.cancel') }}
                </button>
            </x-dialog-drawer>
        @else
            <x-nothing-found :description="null" />
            <a
                href="{{ route('persons.device-requests', [legalEntity(), 'person' => $personId]) }}"
                class="button-minor"
            >{{ __('forms.back') }}</a>
        @endif
    </div>
</x-layouts.patient>
