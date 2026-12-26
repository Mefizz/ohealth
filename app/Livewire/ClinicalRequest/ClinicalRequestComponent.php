<?php

declare(strict_types=1);

namespace App\Livewire\ClinicalRequest;

use App\Classes\eHealth\EHealth;
use App\Enums\Person\EncounterStatus;
use App\Enums\ResourceType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\ClinicalRequest\Forms\ClinicalRequestDraftForm;
use App\Livewire\EncounterPackage\EncounterDocumentCreate;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Encounter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Page of a request the patient gets from a doctor: a service, medication or device request.
 * Keeps the context the kinds of requests share: the encounter, the requester, the authentication methods of the patient
 * and the care plan activity the request is based on. A request is issued either separately or under a care plan.
 */
abstract class ClinicalRequestComponent extends EncounterDocumentCreate
{
    /**
     * Number of the latest encounters offered on the patient page.
     */
    protected const int ENCOUNTERS_LIMIT = 50;

    /**
     * Encounter chosen on the patient page.
     *
     * @var string
     */
    public string $selectedEncounterId = '';

    /**
     * Whether the request is issued under a care plan.
     *
     * @var bool
     */
    public bool $isInCarePlan = false;

    /**
     * Local ID of the chosen care plan.
     *
     * @var string
     */
    public string $carePlanId = '';

    /**
     * Local ID of the chosen activity of the care plan.
     *
     * @var string
     */
    public string $activityId = '';

    /**
     * Quantity of the activity left for new requests, null when the activity sets no quantity.
     *
     * @var float|null
     */
    #[Locked]
    public ?float $remainingQuantity = null;

    /**
     * Local ID of the employee who issues the request, null when there is no such employee.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $requesterId = null;

    /**
     * Local ID of the division the request is issued in.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $divisionId = null;

    /**
     * Authentication methods the patient can be informed with.
     *
     * @var list<array{uuid: string, label: string}>
     */
    #[Locked]
    public array $authMethods = [];

    /**
     * Form of the draft.
     *
     * @return ClinicalRequestDraftForm
     */
    abstract protected function draftForm(): ClinicalRequestDraftForm;

    /**
     * Kind of the care plan activities the request can be based on.
     *
     * @return string
     */
    abstract protected function activityKind(): string;

    /**
     * Fill the form from the chosen activity.
     *
     * @param  CarePlanActivity  $activity
     * @return void
     */
    abstract protected function fillFromActivity(CarePlanActivity $activity): void;

    /**
     * Quantity of the activity taken by its other requests, drafts included.
     *
     * @param  CarePlanActivity  $activity
     * @return float
     */
    abstract protected function issuedQuantity(CarePlanActivity $activity): float;

    /**
     * Encounters the request can be issued in, the latest first.
     *
     * @return list<array{id: int, label: string}>
     */
    #[Computed]
    public function encounters(): array
    {
        if (!$this->isEncounterOptional()) {
            return [];
        }

        return $this->eligibleEncounters()
            ->with('period')
            ->latest('id')
            ->limit(self::ENCOUNTERS_LIMIT)
            ->get()
            ->map(static fn(Encounter $encounter): array => [
                'id' => $encounter->id,
                'label' => trim($encounter->period?->end . ' · №' . $encounter->id, ' ·'),
            ])
            ->all();
    }

    /**
     * Care plans the request can be issued under.
     *
     * @return list<array{id: int, label: string}>
     */
    #[Computed]
    public function carePlans(): array
    {
        if (!$this->isInCarePlan) {
            return [];
        }

        return $this->eligibleCarePlans()
            ->latest('id')
            ->get()
            ->map(static fn(CarePlan $carePlan): array => ['id' => $carePlan->id, 'label' => $carePlan->displayTitle()])
            ->all();
    }

    /**
     * Activities of the chosen care plan the request can be based on.
     *
     * @return list<array{id: int, label: string}>
     */
    #[Computed]
    public function activities(): array
    {
        if (!$this->isInCarePlan || $this->carePlanId === '') {
            return [];
        }

        return $this->eligibleActivities()
            ->with(['productReferenceIdentifier', 'kindConcept.coding'])
            ->get()
            ->filter($this->isActivityEligible(...))
            ->map(static fn(CarePlanActivity $activity): array => [
                'id' => $activity->id,
                'label' => ($activity->productReferenceIdentifier?->displayValue ?? $activity->description)
                    ?: __('referrals.activity_number', ['number' => $activity->id]),
            ])
            ->values()
            ->all();
    }

    /**
     * Issue the request in the chosen encounter.
     *
     * @return void
     */
    public function updatedSelectedEncounterId(): void
    {
        if (!$this->isEncounterOptional()) {
            return;
        }

        $encounter = $this->eligibleEncounters()->find((int) $this->selectedEncounterId);

        $this->encounterId = $encounter?->id;
        $this->encounterUuid = (string) $encounter?->uuid;
        $this->loadEncounter();
        $this->resetValidation('form.encounterUuid');
    }

    /**
     * Clear the care plan once the way the request is issued is changed.
     *
     * @return void
     */
    public function updatedIsInCarePlan(): void
    {
        $this->carePlanId = '';
        $this->clearActivity();
    }

    /**
     * Clear the activity of the care plan chosen before.
     *
     * @return void
     */
    public function updatedCarePlanId(): void
    {
        $this->clearActivity();
    }

    /**
     * Base the request on the chosen activity.
     *
     * @return void
     */
    public function updatedActivityId(): void
    {
        $activity = $this->findActivity();

        if ($activity === null) {
            $this->clearActivity();

            return;
        }

        $this->draftForm()->basedOn = [
            ['uuid' => (string) $activity->carePlan->uuid, 'type' => ResourceType::CARE_PLAN->value],
            ['uuid' => (string) $activity->uuid, 'type' => ResourceType::ACTIVITY->value],
        ];
        $this->remainingQuantity = $this->remainingQuantity($activity);
        $this->fillFromActivity($activity);
        $this->resetValidation();
    }

    /**
     * Fill the context of the request, which the user does not enter.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        $this->draftForm()->patientUuid = $this->uuid;

        $this->loadEncounter();
        $this->loadAuthMethods();
        $this->restoreActivity();
    }

    /**
     * Fill the form from the encounter the request is issued in.
     *
     * @return void
     */
    protected function loadEncounter(): void
    {
        $encounter = $this->resolveEncounterModelForStandalone();

        $this->draftForm()->encounterUuid = (string) $encounter?->uuid;
        $this->draftForm()->episodeUuid = (string) $encounter?->episode?->value;
        $this->loadRequester($encounter);
    }

    /**
     * Set the employee of the user who performed the encounter as the requester, or the doctor the user works as:
     * eHealth accepts only employees of the user.
     *
     * @param  Encounter|null  $encounter
     * @return void
     */
    protected function loadRequester(?Encounter $encounter): void
    {
        $requester = Employee::forUserInLegalEntity(Auth::user(), legalEntity())
            ->whereNotNull('uuid')
            ->whereUuid($encounter?->performer?->value)
            ->first() ?? Auth::user()->activeDoctorEmployee();

        $this->requesterId = $requester?->id;
        $this->divisionId = $requester?->division_id
            ?? Division::whereNotNull('uuid')->whereUuid($encounter?->division?->value)->value('id');

        $this->draftForm()->requesterEmployeeUuid = (string) $requester?->uuid;
        $this->draftForm()->requesterLegalEntityUuid = (string) $requester?->legalEntity?->uuid;
    }

    /**
     * Get the authentication methods of the patient. The request can be issued without informing the patient,
     * so it stays available when eHealth does not return them.
     *
     * @return void
     */
    protected function loadAuthMethods(): void
    {
        try {
            $authMethods = EHealth::person()->getAuthMethods($this->uuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting authentication methods of the patient');

            return;
        } catch (ValidationException $exception) {
            $this->handleOperationErrors($exception, 'Authentication methods of the patient are not valid');

            return;
        }

        foreach ($authMethods as $authMethod) {
            if (isset($authMethod['uuid'])) {
                $this->authMethods[] = [
                    'uuid' => $authMethod['uuid'],
                    'label' => implode(' · ', array_filter([$authMethod['type'], $authMethod['phone_number'] ?? null])),
                ];
            }
        }
    }

    /**
     * Choose the care plan and the activity the stored draft is based on.
     * They stay empty when requests can no longer be based on them.
     *
     * @return void
     */
    protected function restoreActivity(): void
    {
        $activityUuid = array_column($this->draftForm()->basedOn, 'uuid', 'type')[ResourceType::ACTIVITY->value] ?? null;

        if ($activityUuid === null) {
            return;
        }

        $activity = CarePlanActivity::whereUuid($activityUuid)
            ->whereIn('care_plan_id', $this->eligibleCarePlans()->select('id'))
            ->first();

        $this->isInCarePlan = true;
        $this->carePlanId = (string) $activity?->carePlanId;
        $this->activityId = (string) $activity?->id;
        $this->remainingQuantity = $activity === null ? null : $this->remainingQuantity($activity);
    }

    /**
     * Issue the request separately from the activity chosen before.
     *
     * @return void
     */
    protected function clearActivity(): void
    {
        $this->activityId = '';
        $this->remainingQuantity = null;
        $this->draftForm()->basedOn = [];
        $this->resetValidation();
    }

    /**
     * Finished encounters of the patient performed by the user in the current legal entity.
     *
     * @return Builder<Encounter>
     */
    protected function eligibleEncounters(): Builder
    {
        return Encounter::forLegalEntity($this->patient())
            ->performedByUser(Auth::user(), legalEntity())
            ->whereStatus(EncounterStatus::FINISHED);
    }

    /**
     * Care plans of the patient that accept requests and that the user can read.
     *
     * @return Builder<CarePlan>
     */
    protected function eligibleCarePlans(): Builder
    {
        return CarePlan::wherePersonId($this->personId)
            ->openForRequests()
            ->readableFor(Auth::user(), legalEntity());
    }

    /**
     * Activities of the chosen care plan.
     *
     * @return Builder<CarePlanActivity>
     */
    protected function eligibleActivities(): Builder
    {
        return CarePlanActivity::whereIn('care_plan_id', $this->eligibleCarePlans()->whereKey((int) $this->carePlanId)->select('id'));
    }

    /**
     * Whether the request can be based on the activity: it is of the same kind and is still carried out.
     *
     * @param  CarePlanActivity  $activity
     * @return bool
     */
    protected function isActivityEligible(CarePlanActivity $activity): bool
    {
        return $activity->resolvedKind() === $this->activityKind() && $activity->isOpenForRequests();
    }

    /**
     * Chosen activity, null when the request cannot be based on it.
     *
     * @return CarePlanActivity|null
     */
    protected function findActivity(): ?CarePlanActivity
    {
        $activity = $this->eligibleActivities()
            ->with([
                'carePlan',
                'productReferenceIdentifier',
                'quantityQuantity',
                'reasonReferences.type.coding',
                'kindConcept.coding',
            ])
            ->find((int) $this->activityId);

        return $activity !== null && $this->isActivityEligible($activity) ? $activity : null;
    }

    /**
     * Quantity of the activity not taken by its other requests, null when the activity sets no quantity.
     *
     * @param  CarePlanActivity  $activity
     * @return float|null
     */
    protected function remainingQuantity(CarePlanActivity $activity): ?float
    {
        $plannedQuantity = $activity->plannedQuantity();

        return $plannedQuantity === null
            ? null
            : max(0.0, $plannedQuantity - $this->issuedQuantity($activity));
    }

    /**
     * Log an error of an eHealth operation other than a refusal of eHealth and show it to the user.
     *
     * @param  Throwable  $exception
     * @param  string  $logMessage
     * @param  string|null  $flashMessage  Message shown instead of the default one
     * @return void
     */
    protected function handleOperationErrors(Throwable $exception, string $logMessage, ?string $flashMessage = null): void
    {
        Log::channel('e_health_errors')->error($logMessage, [
            'class' => static::class,
            'exception' => $exception::class,
            'error_message' => $exception->getMessage(),
        ]);

        Session::flash('error', $flashMessage ?? __('referrals.messages.operation_failed'));
    }
}
