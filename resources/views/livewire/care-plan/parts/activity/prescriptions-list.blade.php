@use('App\Enums\Person\MedicationRequestStatus')
@use('App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest')
@use('Carbon\CarbonImmutable')

<div class="rounded-xl border border-gray-100 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
    <div class="mb-4 flex items-center justify-between gap-4">
        <h3 class="text-sm font-bold tracking-wider text-gray-500 uppercase dark:text-gray-400">
            {{ __('medication-requests.issued_prescriptions') }} ({{ count($activePrescriptions) }})
        </h3>
        @can('medication_request:read')
            <button
                type="button"
                class="flex items-center gap-1 text-xs font-semibold text-teal-600 dark:text-teal-400"
                @click="$dispatch('synchronize-medication-requests')"
            >
                @icon('refresh', 'w-3.5 h-3.5')
                {{ __('medication-requests.synchronize') }}
            </button>
        @endcan
    </div>

    @if ($activePrescriptions === [])
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('medication-requests.no_prescriptions_for_activity') }}</p>
    @endif

    <div class="space-y-3">
        @foreach ($activePrescriptions as $prescription)
            <div
                class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-100 bg-gray-50 p-3 text-sm dark:border-gray-700 dark:bg-gray-700/40"
                wire:key="care-plan-prescription-{{ $prescription['id'] }}"
            >
                <div class="flex flex-wrap items-center gap-4">
                    <span class="font-bold text-gray-900 dark:text-white">№ {{ $prescription['requestNumber'] ?? '—' }}</span>
                    <span class="text-gray-500">{{ __('care-plan.quantity') }}: {{ (float) $prescription['medicationQty'] }}</span>
                    @if ($prescription['startedAt'] !== null && $prescription['endedAt'] !== null)
                        <span class="text-xs text-gray-400">
                            {{ CarbonImmutable::parse($prescription['startedAt'])->format(config('app.date_format')) }} —
                            {{ CarbonImmutable::parse($prescription['endedAt'])->format(config('app.date_format')) }}
                        </span>
                    @endif
                    <span class="badge {{ MedicationRequestStatus::colorFor($prescription['status']) }}">
                        {{ MedicationRequestStatus::labelFor($prescription['status']) }}
                    </span>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    @if ($prescription['isIssued'])
                        @include('livewire.medication-request.parts.issued-actions', ['actionClass' => 'flex items-center gap-1 text-xs'])
                    @elseif ($prescription['encounterId'] !== null)
                        @can('create', [MedicationRequestRequest::class, legalEntity()])
                            <a
                                href="{{ route('persons.encounters.eprescriptions.edit', ['legalEntity' => legalEntity(), 'person' => $carePlan->personId, 'encounter' => $prescription['encounterId'], 'medicationRequest' => $prescription['id']]) }}"
                                class="flex items-center gap-1 text-xs"
                            >
                                @icon('edit', 'w-4 h-4 shrink-0')
                                {{ __('medication-requests.open_request') }}
                            </a>
                        @endcan
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</div>
