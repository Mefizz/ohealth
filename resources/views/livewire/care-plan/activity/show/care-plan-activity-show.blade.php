@use(App\Enums\CarePlanActivityKind)
@use('App\Enums\JobStatus')
@use('App\Models\MedicalEvents\Sql\DeviceRequestRequest')
@use('App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest')

<section
    class="section-form"
    data-livewire-background-actions="checkSubmissionStatus checkPlanSyncStatus checkApprovalJobStatus checkSmsResendStatus event:care-plan-approvals-changed"
>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <x-header-navigation class="breadcrumb-form">
        <x-slot name="titleMarker">
            <x-ehealth-marker scope="mixed" />
        </x-slot>
        <x-slot name="title">
            {{ __('care-plan.prescriptions') }} — {{ __('care-plan.care_plan') }} №{{ $carePlan->requisition ?? $carePlan->id }}
        </x-slot>
    </x-header-navigation>

    @php
        $activitySubmissionPending = in_array($submissionStates[$activity->uuid]['status'] ?? null, [JobStatus::PENDING->value, JobStatus::PROCESSING->value], true);
        $activitySubmissionProcessed = ($submissionStates[$activity->uuid]['status'] ?? null) === JobStatus::PROCESSED->value;
        $hasPendingSubmission = collect($submissionStates)->contains(fn($state) => in_array($state['status'], [JobStatus::PENDING->value, JobStatus::PROCESSING->value], true));
        $resolvedKind = $activity->resolvedKind();
        $activityStatus = is_array($activity->status) ? ($activity->status['coding'][0]['code'] ?? ($activity->status['text'] ?? '')) : $activity->status;
    @endphp

    @if ($resolvedKind === 'service_request')
        <livewire:service-request.service-request-cancellation
            :person-id="$carePlan->personId"
            :key="'service-request-cancellation-' . $activity->id"
        />
        <livewire:service-request.service-request-memo
            :person-id="$carePlan->personId"
            :key="'service-request-memo-' . $activity->id"
        />
        <livewire:service-request-request.service-request-request-submission
            :person-id="$carePlan->personId"
            :key="'service-request-request-submission-' . $activity->id"
        />
        @can('manageActivities', $carePlan)
            <livewire:service-request-request.care-plan-service-request-request
                :care-plan-id="$carePlan->id"
                :key="'care-plan-service-request-request-' . $activity->id"
            />
        @endcan
    @endif

    @if ($resolvedKind === 'device_request')
        @can('viewAny', DeviceRequestRequest::class)
            <livewire:device-request-request.device-request-request-submission
                :person-id="$carePlan->personId"
                :key="'device-request-request-submission-' . $activity->id"
            />
            <livewire:device-request.device-request-memo
                :person-id="$carePlan->personId"
                :key="'device-request-memo-' . $activity->id"
            />
        @endcan
    @endif

    @if ($resolvedKind === 'medication_request')
        @include('livewire.medication-request.parts.issued-components', ['personId' => $carePlan->personId, 'carePlanUuid' => $carePlan->uuid])
    @endif

    <div
        class="form shift-content space-y-6 px-4"
    >
        @include('livewire.care-plan.parts.activity.submission-status')

        @if (!$this->canManageActivities && !$this->isTerminalCarePlan)
            <p
                class="rounded-lg border border-yellow-300 bg-yellow-50 p-4 text-sm text-yellow-800 dark:border-yellow-900 dark:bg-gray-800 dark:text-yellow-300"
                role="status"
            >
                {{ __('care-plan.prescribing_patient_access_required') }}
            </p>
        @endif

        @if ($planSyncBatchId !== null)
            <div wire:poll.3s="checkPlanSyncStatus" role="status" class="text-sm">
                {{ __('care-plan.sync_processing') }}
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-start gap-3">
            @if (filled($activity->uuid) || filled($carePlan->uuid))
                <x-buttons.sync wire:click="sync" wire:loading.attr="disabled" wire:target="sync" />
            @endif

            @if ($this->canManageActivities && !$activitySubmissionPending && !$activitySubmissionProcessed && in_array(strtoupper($activityStatus), ['NEW', 'DRAFT']))
                @if ($activity->resolvedKind() === CarePlanActivityKind::SERVICE_REQUEST->value)
                    <button
                        type="button"
                        class="button-minor"
                        wire:click="$dispatch('edit-care-plan-service-activity', { activityId: {{ $activity->id }} })"
                    >
                        {{ __('forms.edit') }}
                    </button>
                @elseif ($activity->resolvedKind() === CarePlanActivityKind::MEDICATION_REQUEST->value)
                    <button
                        type="button"
                        class="button-minor"
                        wire:click="$dispatch('edit-care-plan-medication-activity', { activityId: {{ $activity->id }} })"
                    >
                        {{ __('forms.edit') }}
                    </button>
                @else
                    <button
                        type="button"
                        class="button-minor"
                        wire:click="$dispatch('edit-care-plan-device-activity', { activityId: {{ $activity->id }} })"
                    >
                        {{ __('forms.edit') }}
                    </button>
                @endif
                <button
                    type="button"
                    class="button-primary-outline"
                    wire:click="$dispatch('sign-care-plan-activity', { activityId: {{ $activity->id }} })"
                >
                    {{ __('care-plan.sign_activity') }}
                </button>
            @elseif ($this->canManageActivities && !$hasPendingSubmission && in_array(strtoupper($activityStatus), ['ACTIVE', 'SCHEDULED', 'IN-PROGRESS', 'IN_PROGRESS', 'ON-HOLD', 'PROCESSED']))
                @if ($resolvedKind === 'medication_request')
                    @can('create', [MedicationRequestRequest::class, legalEntity()])
                        <a
                            href="{{ route('persons.medication-requests.create', ['legalEntity' => legalEntity(), 'person' => $carePlan->personId, 'activity' => $activity->id]) }}"
                            class="button-primary"
                        >{{ __('care-plan.issue_eprescription') }}</a>
                    @endcan
                @endif
                @if ($resolvedKind === 'device_request')
                    @can('create', DeviceRequestRequest::class)
                        <a
                            href="{{ route('persons.device-requests.create', ['legalEntity' => legalEntity(), 'person' => $carePlan->personId, 'activity' => $activity->id]) }}"
                            class="button-primary"
                        >{{ __('care-plan.issue_device_eprescription') }}</a>
                    @endcan
                @elseif ($resolvedKind === 'service_request')
                    <button
                        type="button"
                        class="button-primary"
                        wire:click="$dispatch('issue-care-plan-service-request', { activityId: {{ $activity->id }} })"
                    >
                        {{ __('care-plan.create_referral') }}
                    </button>
                @endif
                @if ($activity->isOpenForRequests())
                    <button
                        type="button"
                        class="button-primary"
                        wire:click="$dispatch('complete-care-plan-activity', { activityId: {{ $activity->id }} })"
                    >
                        {{ __('forms.complete') }}
                    </button>
                    <button
                        type="button"
                        class="button-minor border-red-200 text-red-500"
                        wire:click="$dispatch('cancel-care-plan-activity', { activityId: {{ $activity->id }} })"
                    >
                        {{ __('forms.cancel') }}
                    </button>
                @endif
            @endif
        </div>

        @include('livewire.care-plan.parts.activity.detail-card', [
            'dictionaries' => $dictionaries,
            'activityProductLabel' => $activityProductLabel,
        ])

        @if ($resolvedKind === 'medication_request')
            @include('livewire.care-plan.parts.activity.prescriptions-list')
        @elseif (in_array($resolvedKind, ['service_request', 'device_request'], true))
            @include('livewire.care-plan.parts.activity.referrals-list')
        @endif

        <div class="flex justify-start pt-4 pb-12">
            <a
                href="{{ route('care-plans.show', [legalEntity(), $carePlan->id]) }}"
                class="button-minor flex items-center gap-2"
                wire:navigate
            >
                @icon('arrow-left', 'w-4 h-4')
                <span>{{ __('forms.back') }}</span>
            </a>
        </div>

        @can('manageActivities', $carePlan)
            <livewire:care-plan.activity.care-plan-service-activity
                :care-plan-id="$carePlan->id"
                :key="'care-plan-service-activity-' . $carePlan->id"
            />
            <livewire:care-plan.activity.care-plan-medication-activity
                :care-plan-id="$carePlan->id"
                :key="'care-plan-medication-activity-' . $carePlan->id"
            />
            <livewire:care-plan.activity.care-plan-device-activity
                :care-plan-id="$carePlan->id"
                :key="'care-plan-device-activity-' . $carePlan->id"
            />
            <livewire:care-plan.activity.care-plan-activity-submission
                :care-plan-id="$carePlan->id"
                :key="'care-plan-activity-submission-' . $carePlan->id"
            />
            <livewire:care-plan.activity.care-plan-activity-cancellation
                :care-plan-id="$carePlan->id"
                :key="'care-plan-activity-cancellation-' . $carePlan->id"
            />
            <livewire:care-plan.activity.care-plan-activity-completion
                :care-plan-id="$carePlan->id"
                :key="'care-plan-activity-completion-' . $carePlan->id"
            />
        @endcan

        @if ($isPolling)
            <div wire:poll.2s="checkApprovalJobStatus" class="hidden"></div>
        @endif
        @if ($showAuthModal)
            @include('livewire.care-plan.modals.authentication')
        @endif
        @if ($showMethodSelectionModal)
            @include('livewire.care-plan.modals.method-selection')
        @endif

    </div>
</section>
