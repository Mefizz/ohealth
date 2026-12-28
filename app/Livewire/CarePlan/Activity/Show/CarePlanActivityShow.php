<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity\Show;

use App\Contracts\SubmittedToEHealth;
use App\Dto\CarePlanActivity\Card;
use App\Dto\CarePlanActivity\Ground;
use App\Dto\CarePlanActivity\PrescriptionRow;
use App\Dto\CarePlanActivity\ReferralRow;
use App\Enums\CarePlanActivityKind;
use App\Enums\JobStatus;
use App\Enums\ResourceType;
use App\Livewire\CarePlan\CarePlanComponent;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\MedicalEvents\Sql\Observation;
use App\Repositories\Repository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

class CarePlanActivityShow extends CarePlanComponent
{
    #[Locked]
    public int $activityId;

    /**
     * Last submissions of the activity and of the requests based on it, by the UUIDs of the submitted records.
     *
     * @var array<string, array{id: int, status: string|null, error: string|null, document: string, number: string|null}>
     */
    #[Locked]
    public array $submissionStates = [];

    public function mount(CarePlan $carePlan, CarePlanActivity $activity): void
    {
        $this->bootCarePlan($carePlan);

        $this->activityId = $activity->id;
        $this->refreshSubmissionStatus();
    }

    public function hydrate(): void
    {
        parent::hydrate();
        $this->refreshSubmissionStatus();
    }

    /**
     * Activity of the care plan shown on the page.
     *
     * @return CarePlanActivity
     */
    #[Computed]
    public function activity(): CarePlanActivity
    {
        return CarePlanActivity::whereCarePlanId($this->carePlan->id)
            ->with([...CarePlanActivity::DETAIL_RELATIONS, 'author.party'])
            ->findOrFail($this->activityId);
    }

    /**
     * Values of the activity shown on the page.
     *
     * @return Card
     */
    #[Computed]
    public function card(): Card
    {
        return objectMapper()->map($this->activity, Card::class);
    }

    /**
     * Requests, prescriptions and referrals based on the activity.
     *
     * @return Collection
     */
    #[Computed]
    public function requests(): Collection
    {
        return $this->activity->requests()
            ->with($this->activity->resolvedKind() === CarePlanActivityKind::MEDICATION_REQUEST->value
                ? ['basedOn', 'context']
                : ['employee.party', 'category.coding', 'priority'])
            ->get();
    }

    /**
     * Service requests or device requests based on the activity.
     *
     * @return list<ReferralRow>
     */
    #[Computed]
    public function referrals(): array
    {
        return $this->requests
            ->map(static fn(SubmittedToEHealth $request): ReferralRow => objectMapper()->map($request, ReferralRow::class))
            ->all();
    }

    /**
     * Prescriptions based on the activity and the requests to issue them. A signed request is left out once
     * its prescription is stored.
     *
     * @return list<PrescriptionRow>
     */
    #[Computed]
    public function prescriptions(): array
    {
        $issuedUuids = $this->requests
            ->filter(static fn(MedicationRequestRequest $request): bool => $request->resourceType === MedicationRequestRequest::TYPE_PRESCRIPTION)
            ->mapWithKeys(static fn(MedicationRequestRequest $prescription): array => [$prescription->uuid => $prescription->personId]);

        $encounterIds = Encounter::whereIn('uuid', $this->requests->pluck('context.value')->filter())->pluck('id', 'uuid');

        return $this->requests
            ->reject(static fn(MedicationRequestRequest $request): bool => $request->resourceType === MedicationRequestRequest::TYPE_REQUEST
                && $request->prescriptionUuid() !== null
                && $issuedUuids->get($request->prescriptionUuid()) === $request->personId)
            ->map(static function (MedicationRequestRequest $request) use ($encounterIds): PrescriptionRow {
                $row = objectMapper()->map($request, PrescriptionRow::class);
                $row->encounterId = $encounterIds[$request->context?->value] ?? null;

                return $row;
            })
            ->values()
            ->all();
    }

    /**
     * Reload the care plan with its documents and the results of their submissions.
     *
     * @return void
     */
    #[On('service-request-updated')]
    #[On('medication-request-updated')]
    #[On('device-request-updated')]
    #[On('care-plan-activity-updated')]
    public function checkSubmissionStatus(): void
    {
        $this->refreshCarePlan();
    }

    /**
     * Reload the results of the submissions and tell the user about the ones finished since the last check.
     * The activity is read after them, since a processed submission has already changed it.
     *
     * @return void
     */
    protected function refreshSubmissionStatus(): void
    {
        $previousStates = $this->submissionStates;
        $this->submissionStates = $this->loadSubmissionStates();
        unset($this->activity, $this->card, $this->requests, $this->referrals, $this->prescriptions);
        $pendingRedirect = Session::get('info') === __('care-plan.submission_pending');
        $latestSubmissionId = collect($this->submissionStates)->max('id');

        foreach ($this->submissionStates as $uuid => $state) {
            if ($uuid !== $this->activity->uuid && $this->activity->resolvedKind() !== CarePlanActivityKind::SERVICE_REQUEST->value) {
                continue;
            }
            $previous = $previousStates[$uuid] ?? [];
            $wasPending = ($previous['id'] ?? null) === $state['id']
                && in_array($previous['status'] ?? null, [JobStatus::PENDING->value, JobStatus::PROCESSING->value], true);
            if (!$wasPending && !($previous === [] && $pendingRedirect && $state['id'] === $latestSubmissionId)) {
                continue;
            }

            if ($pendingRedirect && in_array($state['status'], [JobStatus::FAILED->value, JobStatus::PROCESSED->value], true)) {
                Session::forget('info');
            }
            if ($state['status'] === JobStatus::FAILED->value) {
                Session::flash('error', $state['error'] ?: __('care-plan.submission_failed_edit_draft'));
            } elseif ($state['status'] === JobStatus::PROCESSED->value) {
                $message = $uuid === $this->activity->uuid
                    ? __($this->activity->status === CarePlanActivity::STATUS_SCHEDULED ? 'care-plan.activity_signed' : 'care-plan.submission_confirmed')
                    : __('care-plan.referral_submission_confirmed');
                if (filled($state['number'])) {
                    $message .= ' ' . __('care-plan.document_number', ['number' => $state['number']]);
                }
                Session::flash('success', $message);
            }
        }
    }

    /**
     * Last submissions of the activity and of the requests based on it.
     *
     * @return array<string, array{id: int, status: string|null, error: string|null, document: string, number: string|null}>
     */
    protected function loadSubmissionStates(): array
    {
        $states = [];

        foreach ([$this->activity, ...$this->requests] as $record) {
            if (!$record instanceof SubmittedToEHealth) {
                continue;
            }

            $state = Repository::carePlanActivity()->submissionState($record);

            if ($state['id'] !== null) {
                $isActivity = $record instanceof CarePlanActivity;
                $states[$record->uuid] = [
                    ...$state,
                    'document' => $isActivity ? __('care-plan.prescriptions') : __('care-plan.document_type_service_referral'),
                    'number' => $isActivity ? null : $record->requestNumber,
                ];
            }
        }

        return $states;
    }

    protected function refreshCarePlan(): void
    {
        parent::refreshCarePlan();
        unset($this->activity, $this->requests);
        $this->refreshSubmissionStatus();
    }

    protected function renderCarePlan()
    {
        return view('livewire.care-plan.activity.show.care-plan-activity-show', [
            'activity' => $this->activity,
            'card' => $this->card,
        ]);
    }

    /**
     * Names of the medical records the activity is planned because of, the reference when the record is not stored.
     *
     * @return list<string>
     */
    #[Computed]
    public function reasonLabels(): array
    {
        $uuids = array_column($this->card->reasonReferences, 'uuid');
        $personId = $this->carePlan->personId;

        $records = [
            ResourceType::CONDITION->value => Condition::wherePersonId($personId)->whereIn('uuid', $uuids)->with('code.coding.icd10')->get()->keyBy('uuid'),
            ResourceType::DIAGNOSTIC_REPORT->value => DiagnosticReport::wherePersonId($personId)->whereIn('uuid', $uuids)->with('code')->get()->keyBy('uuid'),
            ResourceType::OBSERVATION->value => Observation::wherePersonId($personId)->whereIn('uuid', $uuids)->with('code')->get()->keyBy('uuid'),
        ];

        return array_map(static function (array $reference) use ($records): string {
            $record = ($records[$reference['type']] ?? null)?->get($reference['uuid']);

            return $record === null
                ? $reference['type'] . '/' . $reference['uuid']
                : objectMapper()->map($record, Ground::class)->name;
        }, $this->card->reasonReferences);
    }

    /**
     * Name of the requested product, its identifier when the dictionaries have no name.
     *
     * @return string|null
     */
    #[Computed]
    public function productLabel(): ?string
    {
        if ($this->card->productUuid === null) {
            return $this->dictionaries['device_definition_classification_type'][$this->card->productCode ?? ''] ?? $this->card->productCode;
        }

        return match ($this->card->kind) {
            CarePlanActivityKind::DEVICE_REQUEST->value => $this->deviceName($this->card->productUuid),
            CarePlanActivityKind::SERVICE_REQUEST->value => $this->serviceName($this->card->productUuid),
            default => $this->card->productUuid,
        };
    }

    /**
     * Name of the device from the dictionary, its UUID when the dictionary has no such device.
     *
     * @param  string  $deviceUuid
     * @return string
     */
    protected function deviceName(string $deviceUuid): string
    {
        $device = dictionary()->deviceDefinitions()->firstWhere('id', $deviceUuid);

        return $device['device_names'][0]['name'] ?? ($device['model_number'] ?? $deviceUuid);
    }

    /**
     * Name of the service, from the service catalog when the activity is stored without it.
     *
     * @param  string  $serviceUuid
     * @return string
     */
    protected function serviceName(string $serviceUuid): string
    {
        $storedName = $this->activity->productReferenceIdentifier?->displayValue;

        if (filled($storedName)) {
            return $storedName;
        }

        $service = $this->findServiceInCatalog(dictionary()->services()->all(), $serviceUuid);

        return filled($service['name'] ?? null)
            ? trim(($service['code'] ?? '') . ' ' . $service['name'])
            : __('care-plan.service_name_unavailable');
    }

    /**
     * Find the service in the tree of the service catalog.
     *
     * @param  array  $nodes
     * @param  string  $serviceId
     * @return array|null
     */
    protected function findServiceInCatalog(array $nodes, string $serviceId): ?array
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            if (($node['id'] ?? null) === $serviceId) {
                return $node;
            }

            foreach (['services', 'groups'] as $childKey) {
                if (!empty($node[$childKey]) && is_array($node[$childKey])) {
                    $service = $this->findServiceInCatalog($node[$childKey], $serviceId);
                    if ($service !== null) {
                        return $service;
                    }
                }
            }
        }

        return null;
    }
}
