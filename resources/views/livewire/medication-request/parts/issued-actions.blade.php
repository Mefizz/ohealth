@use('App\Enums\Person\MedicationRequestStatus')

@php
    $isActive = MedicationRequestStatus::resolve($prescription['status']) === MedicationRequestStatus::ACTIVE;
@endphp

@if ($isActive)
    <button type="button" class="{{ $actionClass }}" @click="$dispatch('print-medication-request', { uuid: @js($prescription['uuid']) })">
        @icon('printer', 'w-4 h-4 shrink-0')
        {{ __('medication-requests.printout') }}
    </button>
    @can('medication_request:resend')
        <button
            type="button"
            class="{{ $actionClass }}"
            @click="confirm(@js(__('medication-requests.resend_confirmation'))) && $dispatch('resend-medication-request-sms', { uuid: @js($prescription['uuid']) })"
        >
            @icon('refresh', 'w-4 h-4 shrink-0')
            {{ __('medication-requests.resend_sms') }}
        </button>
    @endcan
@endif
@can('medication_dispense:read')
    <button
        type="button"
        class="{{ $actionClass }}"
        @click="$dispatch('show-medication-request-dispenses', { uuid: @js($prescription['uuid']) })"
    >
        @icon('file-text', 'w-4 h-4 shrink-0')
        {{ __('medication-requests.dispenses') }}
    </button>
@endcan
@if ($isActive)
    @can('medication_request:reject')
        <button type="button" class="{{ $actionClass }}" @click="$dispatch('reject-medication-request', { uuid: @js($prescription['uuid']) })">
            @icon('x-circle', 'w-4 h-4 shrink-0')
            {{ __('medication-requests.reject') }}
        </button>
    @endcan
@endif
