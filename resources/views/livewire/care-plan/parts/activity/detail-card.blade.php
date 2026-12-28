@use('App\Enums\CarePlanActivityKind')
@use('App\Enums\JobStatus')
@use('Illuminate\Support\Facades\Lang')

@php
    $kindKey = 'care-plan.activity_kind.' . $card->kind;
    $kindLabel = Lang::has($kindKey) ? __($kindKey) : $card->kind;
    $statusKey = 'care-plan.status.' . strtolower((string) $card->status);
    $statusLabel = match (true) {
        $activitySubmissionPending => JobStatus::PENDING->label(),
        Lang::has($statusKey) => __($statusKey),
        default => $card->status,
    };
    $units = ($dictionaries['device_unit'] ?? []) + ($dictionaries['MEDICATION_UNIT'] ?? []);
    $quantityUnit = $units[$card->quantityCode ?? ''] ?? $card->quantityCode;
    $remainingUnit = $units[$card->remainingQuantityCode ?? ''] ?? ($card->remainingQuantityCode ?? $quantityUnit);
    $dailyAmountUnit = $units[$card->dailyAmountCode ?? ''] ?? $card->dailyAmountCode;
@endphp

{{-- TV 3.10.3.2.4 activity detail display checklist (T052):
     author, product, reason_code, reason_reference, goal, quantity(+unit),
     remaining_quantity(+unit), scheduled_period; medication extras: daily_amount,
     description, program, status, status_reason; + outcome_* when present (3.10.3.2.5). --}}
<div class="rounded-xl border border-gray-100 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <h2 class="text-xl font-bold text-gray-900 dark:text-white">{{ $kindLabel ?: '-' }}</h2>
            <p class="mt-1 text-sm text-gray-500">
                @if ($card->uuid)
                    ID:
                    <span class="font-mono">{{ $card->uuid }}</span>
                @else
                    ID:
                    <span class="font-mono">{{ $card->id }} ({{ __('care-plan.status.draft') }})</span>
                @endif
            </p>
        </div>
        <span class="badge {{ in_array(strtoupper((string) $card->status), ['NEW', 'DRAFT']) ? 'badge-yellow' : 'badge-green' }}">
            {{ $statusLabel }}
        </span>
    </div>

    <div class="grid grid-cols-1 gap-6 text-sm md:grid-cols-2 lg:grid-cols-3">
        <div>
            <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('care-plan.author') }}
            </div>
            <div class="text-gray-900 dark:text-white">{{ $card->authorName ?: '—' }}</div>
        </div>

        <div>
            <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('care-plan.status_label') }}
            </div>
            <div class="text-gray-900 dark:text-white">{{ $statusLabel ?: '—' }}</div>
        </div>

        @if ($this->productLabel)
            <div class="md:col-span-2 lg:col-span-3">
                <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                    {{ __('care-plan.assignment') }}
                </div>
                <div class="text-gray-900 dark:text-white">{{ $this->productLabel }}</div>
                @if ($card->productUuid !== null && $this->productLabel !== $card->productUuid)
                    <div class="mt-1 font-mono text-xs text-gray-400">{{ $card->productUuid }}</div>
                @endif
            </div>
        @endif

        <div>
            <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('care-plan.grounds_for_prescription') }}
            </div>
            <div class="text-gray-900 dark:text-white">{{ $card->reasonCode ?: '—' }}</div>
        </div>

        <div class="md:col-span-2">
            <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('care-plan.justification_of_grounds') }}
            </div>
            <div class="text-gray-900 dark:text-white">
                @if ($this->reasonLabels !== [])
                    <ul class="list-inside list-disc space-y-0.5">
                        @foreach ($this->reasonLabels as $ref)
                            <li>{{ $ref }}</li>
                        @endforeach
                    </ul>
                @else
                    —
                @endif
            </div>
        </div>

        <div class="md:col-span-2 lg:col-span-3">
            <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('care-plan.expected_result') }}
            </div>
            <div class="text-gray-900 dark:text-white">
                @if ($card->goals !== [])
                    {{ implode(', ', $card->goals) }}
                @else
                    —
                @endif
            </div>
        </div>

        @if ($card->programUuid)
            <div>
                <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                    {{ __('care-plan.program') }}
                </div>
                <div class="text-gray-900 dark:text-white">{{ $dictionaries['medical_programs'][$card->programUuid] ?? $card->programUuid }}</div>
            </div>
        @endif

        <div>
            <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('care-plan.quantity') }}
            </div>
            <div class="text-gray-900 dark:text-white">
                {{ $card->quantity ?? '—' }}
                @if ($quantityUnit)
                    {{ $quantityUnit }}
                @endif
            </div>
        </div>

        <div>
            <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('care-plan.remaining_quantity') }}
            </div>
            <div class="text-gray-900 dark:text-white">
                {{ $card->remainingQuantity ?? '—' }}
                @if ($card->remainingQuantity !== null && $remainingUnit)
                    {{ $remainingUnit }}
                @endif
            </div>
        </div>

        @if ($card->kind === CarePlanActivityKind::MEDICATION_REQUEST->value)
            <div>
                <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                    {{ __('care-plan.daily_amount') }}
                </div>
                <div class="text-gray-900 dark:text-white">
                    {{ $card->dailyAmount ?? '—' }}
                    @if ($card->dailyAmount !== null && $dailyAmountUnit)
                        {{ $dailyAmountUnit }}
                    @endif
                </div>
            </div>
        @endif

        <div>
            <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('forms.start_date') }}
            </div>
            <div class="text-gray-900 dark:text-white">
                {{ $card->periodStart ?: '—' }}
            </div>
        </div>
        <div>
            <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('forms.end_date') }}
            </div>
            <div class="text-gray-900 dark:text-white">
                {{ $card->periodEnd ?: '—' }}
            </div>
        </div>

        @if ($card->statusReason)
            <div class="md:col-span-2 lg:col-span-3">
                <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                    {{ __('care-plan.status_reason') }}
                </div>
                <div class="text-gray-900 dark:text-white">{{ $card->statusReason }}</div>
            </div>
        @endif

        @if ($card->outcomes !== [] || $card->outcomeReferences !== [])
            <div>
                <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                    {{ __('care-plan.outcome_dictionary') }}
                </div>
                <div class="text-gray-900 dark:text-white">{{ implode(', ', $card->outcomes) ?: '—' }}</div>
            </div>
            <div class="md:col-span-2">
                <div class="mb-1 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                    {{ __('care-plan.activity_outcomes') }}
                </div>
                <div class="font-mono text-xs text-gray-900 dark:text-white">{{ implode(', ', $card->outcomeReferences) ?: '—' }}</div>
            </div>
        @endif
    </div>

    @if ($card->description)
        <div class="mt-6">
            <div class="mb-2 text-xs font-semibold tracking-wider text-gray-400 uppercase">
                {{ __('care-plan.description') }}
            </div>
            <div class="text-sm whitespace-pre-line text-gray-700 dark:text-gray-300">{{ $card->description }}</div>
        </div>
    @endif
</div>
