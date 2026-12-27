{{-- Components the actions on the issued prescriptions of the patient call by events --}}
<livewire:medication-request.medication-request-synchronization
    :person-id="$personId"
    :care-plan-uuid="$carePlanUuid ?? null"
    :key="'medication-request-synchronization-' . $personId"
/>
<livewire:medication-request.medication-request-memo
    :person-id="$personId"
    :key="'medication-request-memo-' . $personId"
/>
<livewire:medication-request.medication-request-dispenses
    :person-id="$personId"
    :key="'medication-request-dispenses-' . $personId"
/>
@can('medication_request:reject')
    <livewire:medication-request.medication-request-rejection
        :person-id="$personId"
        :key="'medication-request-rejection-' . $personId"
    />
@endcan
