<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Dto\CarePlan\Card;
use App\Dto\CarePlan\Form as CarePlanFormData;
use App\Dto\CarePlan\RegistryRow;
use App\Dto\CarePlanActivity\Ground;
use App\Dto\ServiceRequest\DraftForm as ServiceRequestDraftFormData;
use App\Enums\CarePlanStatus;
use App\Enums\JobStatus;
use App\Enums\ResourceType;
use App\Models\CarePlan;
use App\Models\Employee\Employee;
use App\Models\Icd10;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Repositories\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

class CarePlanShow extends CarePlanComponent
{
    /**
     * Last submission of the care plan.
     *
     * @var array{id?: int|null, status?: string|null, error?: string|null}
     */
    #[Locked]
    public array $planSubmission = [];

    /**
     * Whether the user is offered to request the access once the care plan is created.
     *
     * @var bool
     */
    #[Locked]
    public bool $activateAfterSubmission = false;

    public bool $showActivationPrompt = false;

    public function mount(CarePlan $carePlan): void
    {
        $this->carePlanId = $carePlan->id;
        $this->refreshCarePlan();
        $this->activateAfterSubmission = true;
        $this->continuePlanActivation();
        if (Session::get('info') === __('care-plan.submission_pending')
            && in_array($this->planSubmission['status'], [JobStatus::PROCESSED->value, JobStatus::FAILED->value], true)) {
            Session::forget('info');
            Session::flash(
                $this->planSubmission['status'] === JobStatus::PROCESSED->value ? 'success' : 'error',
                $this->planSubmission['status'] === JobStatus::PROCESSED->value ? __('care-plan.submission_confirmed') : ($this->planSubmission['error'] ?: __('care-plan.submission_failed_edit_draft')),
            );
        }
    }

    /**
     * Read the care plan with its submission again and tell the user about the submission finished since the last check.
     *
     * @return void
     */
    #[On('submission-processed')]
    #[On('submission-rejected')]
    #[On('care-plan-submission-status-updated')]
    #[On('service-request-updated')]
    #[On('medication-request-updated')]
    #[On('care-plan-activity-updated')]
    public function checkPlanSubmissionStatus(): void
    {
        $previousStatus = $this->planSubmission['status'] ?? null;
        $this->refreshCarePlan();
        if ($previousStatus !== $this->planSubmission['status'] && $this->planSubmission['status'] === JobStatus::FAILED->value) {
            Session::flash('error', $this->planSubmission['error'] ?: __('care-plan.submission_failed_edit_draft'));
        } elseif ($previousStatus !== $this->planSubmission['status'] && $this->planSubmission['status'] === JobStatus::PROCESSED->value) {
            Session::flash('success', __('care-plan.submission_confirmed'));
        }
        $this->continuePlanActivation();
    }

    public function hydrate(): void
    {
        $this->checkPlanSubmissionStatus();
    }

    /**
     * Whether the care plan is a local draft that can be signed.
     *
     * @return bool
     */
    #[Computed]
    public function canSignPlan(): bool
    {
        return CarePlanStatus::fromStored($this->carePlan->status) === CarePlanStatus::DRAFT
            && ($this->planSubmission['status'] ?? null) !== JobStatus::PROCESSED->value
            && $this->isSettled();
    }

    /**
     * Whether the user can ask the patient for the access to the created care plan.
     *
     * @return bool
     */
    #[Computed]
    public function canRequestPatientApproval(): bool
    {
        return filled($this->carePlan->uuid)
            && CarePlanStatus::fromStored($this->carePlan->status) === CarePlanStatus::PENDING
            && !$this->isInpatientPlanOfCurrentOrganization
            && $this->isSettled()
            && !$this->hasGrantedApprovalForCurrentDoctor();
    }

    /**
     * Whether the care plan is an inpatient one managed by the legal entity.
     *
     * @return bool
     */
    #[Computed]
    public function isInpatientPlanOfCurrentOrganization(): bool
    {
        return $this->carePlan->isInpatientOf(legalEntity());
    }

    /**
     * Whether the user can get the access to the inpatient care plan, which the patient does not confirm.
     *
     * @return bool
     */
    #[Computed]
    public function canRequestInpatientAccess(): bool
    {
        return $this->isInpatientPlanOfCurrentOrganization
            && in_array(CarePlanStatus::fromStored($this->carePlan->status), [CarePlanStatus::PENDING, CarePlanStatus::ACTIVE], true)
            && $this->isSettled()
            && !$this->hasGrantedApprovalForCurrentDoctor()
            && !$this->isInpatientAccessPending();
    }

    /**
     * Values of the care plan shown on the page.
     *
     * @return Card
     */
    #[Computed]
    public function card(): Card
    {
        return objectMapper()->map($this->carePlan, Card::class);
    }

    /**
     * Diagnoses the care plan addresses. The ones stored as conditions of the patient have a date.
     *
     * @return list<array{date: string, name: string}>
     */
    #[Computed]
    public function diagnoses(): array
    {
        $addresses = collect($this->carePlan->addresses ?? []);

        $conditions = Condition::wherePersonId($this->carePlan->personId)
            ->whereIn('uuid', $addresses->pluck('reference.identifier.value')->filter())
            ->with('code.coding')
            ->get()
            ->keyBy('uuid');

        $icd10Names = Icd10::whereIn('code', $addresses->pluck('coding.*.code')
            ->concat($conditions->pluck('code.coding.*.code'))
            ->flatten()
            ->filter())->pluck('description', 'code');

        return $addresses->map(static function (array $address) use ($conditions, $icd10Names): array {
            $condition = $conditions->get(data_get($address, 'reference.identifier.value'));
            $codings = $condition?->code?->coding->toArray() ?? ($address['coding'] ?? []);
            $text = $condition?->code?->text ?? ($address['text'] ?? '');

            $names = array_map(static function (array $coding) use ($icd10Names, $text): string {
                $name = $coding['system'] === 'eHealth/ICD10_AM/condition_codes'
                    ? $icd10Names->get($coding['code'])
                    : dictionary()->basics()->descriptionAt($coding['system'], $coding['code'], null);

                return implode(' — ', array_filter([$coding['code'], $name ?? $text]));
            }, $codings);

            return [
                'date' => Ground::date($condition?->onsetDate),
                'name' => implode(', ', $names) ?: ($text ?: '-'),
            ];
        })->unique('name')->values()->all();
    }

    /**
     * Episodes among the supporting info of the care plan.
     *
     * @return list<array{date: string, name: string}>
     */
    #[Computed]
    public function episodes(): array
    {
        $uuids = array_column(CarePlanFormData::episodes($this->carePlan->supportingInfoReferences), 'uuid');

        $episodes = Episode::wherePersonId($this->carePlan->personId)
            ->whereIn('uuid', $uuids)
            ->with('period')
            ->get()
            ->keyBy('uuid');

        $displayValues = $this->carePlan->supportingInfoReferences->pluck('displayValue', 'value');

        return array_map(static fn(string $uuid): array => [
            'date' => RegistryRow::date($episodes->get($uuid)?->period?->toLocal()['start']),
            'name' => $episodes->get($uuid)?->name ?? ($displayValues->get($uuid) ?? __('care-plan.reference_unavailable')),
        ], $uuids);
    }

    /**
     * Medical records among the supporting info of the care plan.
     *
     * @return list<array{date: string, name: string}>
     */
    #[Computed]
    public function medicalRecords(): array
    {
        $references = collect(ServiceRequestDraftFormData::resources($this->carePlan->supportingInfoReferences))
            ->where('type', '!=', ResourceType::EPISODE_OF_CARE->value)
            ->values()
            ->all();
        $grounds = $this->storedGrounds($references);
        $displayValues = $this->carePlan->supportingInfoReferences->pluck('displayValue', 'value');

        return array_map(static fn(array $reference): array => [
            'date' => $grounds[$reference['type']][$reference['uuid']]->date ?? '-',
            'name' => $grounds[$reference['type']][$reference['uuid']]->name
                ?? ($displayValues->get($reference['uuid']) ?? __('care-plan.reference_unavailable')),
        ], $references);
    }

    /**
     * Details of the signed care plan as eHealth keeps them, null until the care plan is active or while only a part
     * of the details is stored.
     *
     * @return array<string, string|list<string>|null>|null
     */
    #[Computed]
    public function remoteDetails(): ?array
    {
        if ($this->carePlan->uuid === null
            || $this->carePlan->detailsSyncedAt === null
            || in_array($this->card->status, [CarePlanStatus::PENDING, CarePlanStatus::DRAFT], true)) {
            return null;
        }

        $encounterId = $this->card->encounterId ?? Encounter::whereUuid($this->carePlan->encounterIdentifier?->value)->value('id');

        return [
            'requisition' => $this->card->requisition,
            'status' => $this->card->statusLabel,
            'category' => $this->card->category,
            'title' => $this->card->title,
            'period' => $this->card->periodLabel,
            'encounter' => $encounterId === null ? __('care-plan.reference_unavailable') : __('care-plan.encounter') . ' №' . $encounterId,
            'supporting_info' => array_column([...$this->episodes, ...$this->medicalRecords], 'name'),
            'addresses' => array_column($this->diagnoses, 'name'),
            'description' => $this->card->description,
            'status_reason' => $this->card->statusReason,
            'note' => $this->card->note,
        ];
    }

    /**
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.care-plan-show', ['carePlan' => $this->carePlan, 'card' => $this->card]);
    }

    /**
     * Read the care plan with its submission again. The submission is read first, since a processed one has already
     * changed the care plan.
     *
     * @return void
     */
    protected function refreshCarePlan(): void
    {
        $carePlan = new CarePlan();
        $carePlan->id = $this->carePlanId;
        $this->planSubmission = Repository::carePlan()->submissionState($carePlan);

        parent::refreshCarePlan();
        unset(
            $this->card,
            $this->diagnoses,
            $this->episodes,
            $this->medicalRecords,
            $this->remoteDetails,
            $this->canSignPlan,
            $this->canRequestPatientApproval,
            $this->canRequestInpatientAccess,
            $this->isInpatientPlanOfCurrentOrganization,
        );
    }

    /**
     * Whether all the details of the care plan are stored and eHealth is not processing its submission.
     *
     * @return bool
     */
    protected function isSettled(): bool
    {
        return !$this->carePlan->requiresFhirImport()
            && !in_array($this->planSubmission['status'] ?? null, [JobStatus::PENDING->value, JobStatus::PROCESSING->value], true)
            && !$this->carePlan->isSubmissionPending();
    }

    /**
     * Employee the access to the care plan is requested for.
     *
     * @return Employee|null
     */
    protected function currentCarePlanEmployee(): ?Employee
    {
        return Auth::user()->getCarePlanWriterEmployee($this->carePlan->termsOfServiceCode())
            ?? Auth::user()->activeDoctorEmployee();
    }

    /**
     * Whether the employee of the user has the access to the care plan.
     *
     * @return bool
     */
    protected function hasGrantedApprovalForCurrentDoctor(): bool
    {
        return $this->carePlan->hasGrantedApprovalForEmployeeUuid($this->currentCarePlanEmployee()?->uuid);
    }

    /**
     * Whether the queue is still getting the access to the inpatient care plan for the employee of the user.
     *
     * @return bool
     */
    protected function isInpatientAccessPending(): bool
    {
        $employeeUuid = $this->currentCarePlanEmployee()?->uuid;

        return $this->carePlan->approvals
            ->sortByDesc('id')
            ->first(static fn(Approval $approval): bool => $approval->grantedTo?->value === $employeeUuid)
            ?->inpatientAccessStatus() === JobStatus::PENDING;
    }

    /**
     * Offer to request the access when the created care plan has none.
     *
     * @return void
     */
    protected function continuePlanActivation(): void
    {
        if (!$this->activateAfterSubmission || !$this->canRequestPatientApproval || Session::get($this->activationPromptSessionKey(), false)) {
            return;
        }
        $this->activateAfterSubmission = false;
        $this->showActivationPrompt = true;
    }

    /**
     * Request the access to the created care plan.
     *
     * @return void
     */
    public function acceptPlanActivation(): void
    {
        Session::put($this->activationPromptSessionKey(), true);
        $this->showActivationPrompt = false;
        $this->dispatch('request-care-plan-approval');
    }

    /**
     * Leave the request for the access for later.
     *
     * @return void
     */
    public function dismissPlanActivation(): void
    {
        Session::put($this->activationPromptSessionKey(), true);
        $this->showActivationPrompt = false;
    }

    /**
     * Session key that keeps the user from being asked twice.
     *
     * @return string
     */
    protected function activationPromptSessionKey(): string
    {
        return 'care-plan.activation-prompt.' . $this->carePlanId . '.' . ($this->planSubmission['id'] ?? 'imported');
    }
}
