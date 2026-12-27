<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Enums\CarePlanStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Repositories\Repository;
use App\Services\Dictionary\DictionaryManager;
use App\Traits\InteractsWithApprovals;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

abstract class CarePlanComponent extends Component
{
    use InteractsWithApprovals;

    // Everything the server derives is #[Locked]: it is sent to the browser on every request
    // and would otherwise come back whatever the client made of it. Only properties bound with
    // wire:model or entangled with Alpine stay writable.

    #[Locked]
    public CarePlan $carePlan;

    #[Locked]
    public array $planSubmission = [];

    #[Locked]
    public ?string $inpatientApprovalStatus = null;

    #[Locked]
    public array $dictionaries = [];

    /** Entangled with Alpine in the method selection modal, so it cannot be locked. */
    #[Locked]
    public array $authMethods = [];

    public bool $showMethodSelectionModal = false;

    #[Locked]
    public ?string $carePlanUuid = null;

    #[Locked]
    public array $activePrescriptions = [];

    #[Locked]
    public array $activeReferrals = [];

    #[Locked]
    public array $availableReports = [];

    #[Locked]
    public array $availableObservations = [];

    #[Locked]
    public array $availableConditions = [];

    public function hydrate(): void
    {
        if (isset($this->carePlan)) {
            $this->authorize('view', $this->carePlan);
            $this->carePlan = app(\App\Repositories\CarePlanRepository::class)->findById($this->carePlan->id);
            if (property_exists($this, 'activity') && isset($this->activity)) {
                $this->activity = $this->ownedActivity($this->activity->id);
            }
        }
    }

    protected function authorizeCarePlanActivityWrite(): void
    {
        $this->authorizeCarePlanWrite();
        // Use fresh consent state for a mutation, even if the page was opened before it expired.
        $plan = app(\App\Repositories\CarePlanRepository::class)->findById($this->carePlan->id);
        $this->authorize('manageActivities', $plan);
    }

    public function getCanManageActivitiesProperty(): bool
    {
        return !$this->isTerminalCarePlan && !$this->carePlan->requiresFhirImport()
            && Auth::user()?->can('manageActivities', $this->carePlan) === true;
    }

    protected function authorizeCarePlanWrite(): void
    {
        $this->authorize('manage', $this->carePlan);
        if ($this->carePlan->requiresFhirImport()) {
            $message = __($this->carePlan->status === CarePlanStatus::DRAFT->value ? 'care-plan.draft_backfill_required' : 'care-plan.full_sync_required');
            Session::flash('error', $message);
            throw \Illuminate\Validation\ValidationException::withMessages(['carePlan' => $message]);
        }
    }

    protected function ownedActivity(int $activityId): CarePlanActivity
    {
        return app(\App\Repositories\CarePlanActivityRepository::class)->findOwned($this->carePlan->id, $activityId);
    }

    protected function bootCarePlan(CarePlan $carePlan): void
    {
        $this->authorize('view', $carePlan);

        $this->carePlan = app(\App\Repositories\CarePlanRepository::class)->findById($carePlan->id);

        $personId = $this->carePlan->personId;

        $grounds = app(\App\Repositories\CarePlanRepository::class)->availableGrounds($personId);
        $this->availableConditions = $grounds['conditions'];
        $this->availableReports = $grounds['reports'];
        $this->availableObservations = $grounds['observations'];

        // Basic dictionaries and medical programs come from different eHealth endpoints.
        // They are loaded separately so a missing optional dictionary cannot leave the
        // programme dropdowns silently empty.
        try {
            $basics = app(DictionaryManager::class)->basics();
            $this->dictionaries['care_plan_categories'] = $basics->byName('eHealth/care_plan_categories')
                ?->asCodeDescription()
                ?->toArray() ?? [];

            $this->dictionaries['device_definition_classification_type'] = $basics->byName('device_definition_classification_type')
                ?->asCodeDescription()
                ?->toArray() ?? [];

            $this->dictionaries['device_unit'] = $basics->byName('device_unit')
                ?->asCodeDescription()
                ?->toArray() ?? [];
        } catch (Exception $exception) {
            Log::warning('CarePlanShow: failed to load basic dictionaries: ' . $exception->getMessage());
        }

        try {
            $programs = app(DictionaryManager::class)->medicalPrograms();
            $this->dictionaries['medical_programs'] = $programs
                ->pluck('name', 'id')
                ->toArray() ?? [];
        } catch (Exception $exception) {
            Log::warning('CarePlanShow: failed to load medical programs: ' . $exception->getMessage());
        }

        $this->carePlanUuid = $this->carePlan->uuid;
        $this->patientId = $this->carePlan->person->uuid;

        $this->loadActivePrescriptions();
        $this->loadActiveReferrals();

    }

    /**
     * Unsigned local draft that still needs a KEP before it exists in eHealth.
     */
    public function getCanSignPlanProperty(): bool
    {
        return $this->carePlanStatusCode() === CarePlanStatus::DRAFT->value
            && !$this->carePlan->requiresFhirImport()
            && !in_array($this->planSubmission['status'] ?? null, [\App\Enums\JobStatus::PENDING->value, \App\Enums\JobStatus::PROCESSING->value, \App\Enums\JobStatus::PROCESSED->value], true)
            && !app(\App\Repositories\CarePlanRepository::class)->hasPendingSubmission($this->carePlan);
    }

    /**
     * Signed in eHealth, still `new`, and the current doctor has no confirmed approval yet.
     */
    public function getCanRequestPatientApprovalProperty(): bool
    {
        return filled($this->carePlan->uuid)
            && !$this->isTerminalCarePlan
            && !$this->isInpatientPlanOfCurrentOrganization
            && !$this->carePlan->requiresFhirImport()
            && $this->carePlanStatusCode() === CarePlanStatus::PENDING->value
            && !in_array($this->planSubmission['status'] ?? null, [\App\Enums\JobStatus::PENDING->value, \App\Enums\JobStatus::PROCESSING->value], true)
            && !$this->hasGrantedApprovalForCurrentDoctor
            && !app(\App\Repositories\CarePlanRepository::class)->hasPendingSubmission($this->carePlan);
    }

    public function getIsInpatientPlanOfCurrentOrganizationProperty(): bool
    {
        return app(\App\Services\MedicalEvents\CarePlanApprovalService::class)->skipsPatientOtp($this->carePlan);
    }

    public function getCanRequestInpatientAccessProperty(): bool
    {
        return $this->isInpatientPlanOfCurrentOrganization
            && !$this->isTerminalCarePlan
            && in_array($this->carePlanStatusCode(), [CarePlanStatus::PENDING->value, CarePlanStatus::ACTIVE->value], true)
            && !$this->carePlan->requiresFhirImport()
            && !$this->hasGrantedApprovalForCurrentDoctor
            && !in_array($this->inpatientApprovalStatus, ['queued', 'pending'], true)
            && !app(\App\Repositories\CarePlanRepository::class)->hasPendingSubmission($this->carePlan);
    }

    public function getHasGrantedApprovalForCurrentDoctorProperty(): bool
    {
        return $this->carePlan->hasGrantedApprovalForEmployeeUuid(
            $this->currentCarePlanEmployee()?->uuid
        );
    }

    #[On('care-plan-approvals-changed')]
    public function onCarePlanApprovalsChanged(): void
    {
        $this->refreshCarePlan();
    }

    protected function currentCarePlanEmployee(): ?Employee
    {
        $user = Auth::user();
        if ($user === null) {
            return null;
        }

        $termsOfService = $this->carePlan->termsOfServiceCode();

        return $user->getCarePlanWriterEmployee(is_string($termsOfService) ? $termsOfService : null)
            ?? $user->activeDoctorEmployee();
    }

    protected function carePlanStatusCode(): string
    {
        return CarePlanStatus::normalize($this->carePlan->status);
    }

    public function getIsTerminalCarePlanProperty(): bool
    {
        return CarePlanStatus::fromStored($this->carePlan->status)->isTerminal();
    }

    protected function guardTerminalCarePlanMutation(): bool
    {
        if (!$this->isTerminalCarePlan) {
            return false;
        }

        Session::flash('error', __('care-plan.cannot_mutate_terminal_care_plan', [
            'status' => CarePlanStatus::labelFor($this->carePlan->status),
        ]));

        return true;
    }

    protected function refreshCarePlan(): void
    {
        $this->carePlan = app(\App\Repositories\CarePlanRepository::class)->findById($this->carePlan->id);
        unset($this->canManageActivities, $this->hasGrantedApprovalForCurrentDoctor, $this->canRequestPatientApproval, $this->canRequestInpatientAccess);
        $repository = app(\App\Repositories\CarePlanActivityRepository::class);
        if (property_exists($this, 'activity') && $this->activity instanceof CarePlanActivity) {
            $this->activity = $repository->findOwned($this->carePlan->id, $this->activity->id);
        }
        $this->loadActivePrescriptions();
        $this->loadActiveReferrals();
    }

    /**
     * Load the prescriptions based on the activities of the care plan, the requests to issue them included.
     *
     * @return void
     */
    protected function loadActivePrescriptions(): void
    {
        $records = Repository::carePlanActivity()
            ->linkedDocuments($this->carePlan->activities->pluck('uuid')->all(), 'medication_request', forDisplay: true)
            ->load('context');
        $encounterIds = Encounter::whereIn('uuid', $records->pluck('context.value')->filter())->pluck('id', 'uuid');

        $this->activePrescriptions = $records->map(static fn(MedicationRequestRequest $record): array => [
            'id' => $record->id,
            'uuid' => $record->uuid,
            'status' => $record->status,
            'requestNumber' => $record->requestNumber,
            'medicationQty' => $record->medicationQty,
            'startedAt' => $record->startedAt,
            'endedAt' => $record->endedAt,
            'basedOnUuid' => $record->basedOn?->value,
            'encounterId' => $encounterIds[$record->context?->value] ?? null,
            'isIssued' => $record->prescriptionUuid() !== null,
        ])->values()->all();
    }

    protected function loadActiveReferrals(): void
    {
        $activityUuids = $this->carePlan->activities->pluck('uuid')->all();
        $repository = app(\App\Repositories\CarePlanActivityRepository::class);
        $this->activeReferrals = [];
        foreach (['service_request', 'device_request'] as $kind) {
            foreach ($repository->linkedDocuments($activityUuids, $kind) as $record) {
                $this->activeReferrals[] = $this->normalizeReferralForView($record, $kind);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function normalizeReferralForView(Model $record, string $kind): array
    {
        $category = $record->category?->text;
        $priority = $record->priority?->text;

        return [
            'uuid' => $record->getAttribute('uuid'),
            'kind' => $kind,
            'based_on_uuid' => $record->basedOn?->value,
            'status' => $record->getAttribute('status'),
            'status_label' => $this->resolveReferralStatusLabel((string) $record->getAttribute('status')),
            'request_number' => $record->getAttribute('request_number'),
            'quantity' => $record->getAttribute('quantity'),
            'started_at' => $kind === 'service_request' ? $record->getRawOriginal('started_at') : $record->getAttribute('started_at'),
            'ended_at' => $kind === 'service_request' ? $record->getRawOriginal('ended_at') : $record->getAttribute('ended_at'),
            'service_id' => $kind === 'service_request' ? $record->getAttribute('service_id') : null,
            'device_id' => $kind === 'device_request' ? $record->getAttribute('device_id') : null,
            'product_code' => $kind === 'service_request'
                ? $record->getAttribute('service_id')
                : $record->getAttribute('device_id'),
            'category' => $category,
            'category_label' => $this->referralCategoryLabel($category),
            'priority' => $priority,
            'priority_label' => $this->referralPriorityLabel($priority),
            'note' => $record->getAttribute('note'),
            'program_id' => $record->getAttribute('program_id'),
            'employee_name' => $record->employee?->full_name ?? null,
        ];
    }

    protected function resolveReferralStatusLabel(string $status): string
    {
        return ServiceRequestStatus::labelFor($status);
    }

    protected function referralCategoryLabel(?string $category): ?string
    {
        if ($category === null || $category === '') {
            return null;
        }

        $key = 'care-plan.referral_category.' . $category;

        return Lang::has($key) ? __($key) : $category;
    }

    protected function referralPriorityLabel(?string $priority): ?string
    {
        if ($priority === null || $priority === '') {
            return null;
        }

        $key = 'care-plan.referral_priority.' . $priority;

        return Lang::has($key) ? __($key) : $priority;
    }

    protected function scopeDocumentsToActivity(string $activityUuid): void
    {
        $this->activePrescriptions = array_values(array_filter(
            $this->activePrescriptions,
            static fn (array $prescription): bool => $prescription['basedOnUuid'] === $activityUuid
        ));

        $this->activeReferrals = array_values(array_filter(
            $this->activeReferrals,
            static fn (array $referral): bool => ($referral['based_on_uuid'] ?? null) === $activityUuid
        ));
    }

    public function render()
    {
        return $this->renderCarePlan();
    }

    abstract protected function renderCarePlan();
}
