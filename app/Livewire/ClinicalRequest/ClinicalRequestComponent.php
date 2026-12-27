<?php

declare(strict_types=1);

namespace App\Livewire\ClinicalRequest;

use App\Classes\eHealth\EHealth;
use App\Dto\CarePlanActivity\Model as CarePlanActivityData;
use App\Enums\CarePlanStatus;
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
use App\Repositories\Repository;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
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
     * Value of the activity field that adds a new activity to the care plan along with the request.
     */
    public const string NEW_ACTIVITY = 'new';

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
     * Local ID of the chosen activity of the care plan, or the value adding a new one.
     *
     * @var string
     */
    public string $activityId = '';

    /**
     * Local ID of the unsigned activity stored along with the draft, null when the draft has none.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $draftActivityId = null;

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
     * @var list<array{uuid: string, label: string, type: string, phone: string}>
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
     * Whether the user can add a new activity to the chosen care plan along with the request.
     *
     * @return bool
     */
    #[Computed]
    public function isNewActivityAllowed(): bool
    {
        return $this->isInCarePlan && $this->findCarePlanForActivity() !== null;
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
     * Switch to issuing the request under a care plan once the chosen medical program requires it.
     *
     * @return void
     */
    public function updatedFormProgramId(): void
    {
        if (!$this->isInCarePlan && $this->draftForm()->isCarePlanRequired()) {
            $this->isInCarePlan = true;
            $this->updatedIsInCarePlan();
            Session::flash('info', __('referrals.program_requires_care_plan'));
        }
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
     * Base the request on the chosen activity or on a new one.
     *
     * @return void
     */
    public function updatedActivityId(): void
    {
        if ($this->activityId === self::NEW_ACTIVITY) {
            $this->startNewActivity();

            return;
        }

        $activity = $this->findActivity();

        if ($activity === null) {
            $this->clearActivity();

            return;
        }

        $this->baseOn($activity->carePlan, (string) $activity->uuid);
        $this->remainingQuantity = $this->remainingQuantity($activity);
        $this->fillFromActivity($activity);
        $this->resetValidation();
    }

    /**
     * Base the request on a new activity of the chosen care plan. The service and the program are chosen on the page.
     *
     * @return void
     */
    protected function startNewActivity(): void
    {
        $carePlan = $this->findCarePlanForActivity();

        if ($carePlan === null) {
            $this->clearActivity();

            return;
        }

        $this->baseOn($carePlan, $this->draftActivity($carePlan)?->uuid ?? Str::uuid()->toString());
        $this->remainingQuantity = null;
        $this->draftForm()->fitPeriodInto($carePlan);
        $this->resetValidation();
    }

    /**
     * Refer the request to the activity of the care plan.
     *
     * @param  CarePlan  $carePlan
     * @param  string  $activityUuid
     * @return void
     */
    protected function baseOn(CarePlan $carePlan, string $activityUuid): void
    {
        $this->draftForm()->basedOn = [
            ['uuid' => (string) $carePlan->uuid, 'type' => ResourceType::CARE_PLAN->value],
            ['uuid' => $activityUuid, 'type' => ResourceType::ACTIVITY->value],
        ];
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
                    'type' => $authMethod['type'],
                    'phone' => (string) ($authMethod['phone_number'] ?? ''),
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

        $isDraft = $activity?->isDraft() ?? false;

        $this->isInCarePlan = true;
        $this->carePlanId = (string) $activity?->carePlanId;
        $this->activityId = $isDraft ? self::NEW_ACTIVITY : (string) $activity?->id;
        $this->draftActivityId = $isDraft ? $activity->id : null;
        $this->remainingQuantity = $activity === null || $isDraft ? null : $this->remainingQuantity($activity);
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
     * Encounters the request can be issued in.
     *
     * @return Builder<Encounter>
     */
    protected function eligibleEncounters(): Builder
    {
        return $this->finishedEncounters();
    }

    /**
     * Finished encounters of the patient performed by the user in the current legal entity.
     *
     * @return Builder<Encounter>
     */
    protected function finishedEncounters(): Builder
    {
        return Encounter::forLegalEntity($this->patient())
            ->performedByUser(Auth::user(), legalEntity())
            ->whereStatus(EncounterStatus::FINISHED);
    }

    /**
     * Finished encounters of the patient performed by the user in the current legal entity today.
     *
     * @return Builder<Encounter>
     */
    protected function encountersFinishedToday(): Builder
    {
        $today = CarbonImmutable::today(config('app.timezone'));

        return $this->finishedEncounters()->whereHas(
            'period',
            static fn(Builder $period): Builder => $period
                ->where('end', '>=', $today->utc()->toDateTimeString())
                ->where('end', '<', $today->addDay()->utc()->toDateTimeString()),
        );
    }

    /**
     * Care plans of the patient that accept requests and that the user can read, along with the ones the user can add
     * a new activity to.
     *
     * @return Builder<CarePlan>
     */
    protected function eligibleCarePlans(): Builder
    {
        return CarePlan::wherePersonId($this->personId)
            ->where(static fn(Builder $carePlan): Builder => $carePlan
                ->where(static fn(Builder $readable): Builder => $readable
                    ->openForRequests()
                    ->readableFor(Auth::user(), legalEntity()))
                ->orWhere(static fn(Builder $writable): Builder => $writable
                    ->openForActivities()
                    ->writableFor(Auth::user(), legalEntity())));
    }

    /**
     * Chosen care plan, null when the user cannot add a new activity to it.
     *
     * @return CarePlan|null
     */
    protected function findCarePlanForActivity(): ?CarePlan
    {
        return CarePlan::wherePersonId($this->personId)
            ->openForActivities()
            ->writableFor(Auth::user(), legalEntity())
            ->find((int) $this->carePlanId);
    }

    /**
     * Unsigned activity of the care plan stored along with the draft, null when there is no such activity.
     *
     * @param  CarePlan  $carePlan
     * @return CarePlanActivity|null
     */
    protected function draftActivity(CarePlan $carePlan): ?CarePlanActivity
    {
        return $carePlan->activities()->whereStatus(CarePlanStatus::DRAFT->value)->find($this->draftActivityId);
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
        return $activity->resolvedKind() === $this->draftForm()->activityKind()->value && $activity->isOpenForRequests();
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
     * Store the draft of the request, along with the draft of the activity when a new one is added to the care plan.
     * The activity stored with the previous version of the draft is deleted once the request is no longer based on it.
     *
     * @template TRequest of Model
     *
     * @param  CarePlan|null  $carePlan  Care plan a new activity is added to
     * @param  Closure(): (TRequest|null)  $storeRequest
     * @return TRequest|null
     * @throws Throwable
     */
    protected function storeWithActivity(?CarePlan $carePlan, Closure $storeRequest): ?Model
    {
        $activity = $carePlan === null
            ? null
            : ($this->draftActivity($carePlan) ?? new CarePlanActivity(['care_plan_id' => $carePlan->id]));

        $request = $activity === null
            ? $storeRequest()
            : Repository::carePlanActivity()->saveWithRequest(
                objectMapper()->map($this->draftForm(), CarePlanActivityData::class),
                $activity->fill(['author_id' => $this->requesterId]),
                $storeRequest,
            );

        if ($request !== null) {
            if ($this->draftActivityId !== null && $this->draftActivityId !== $activity?->id) {
                $this->deleteUnusedActivity($this->draftActivityId);
            }

            $this->draftActivityId = $activity?->id;
        }

        return $request;
    }

    /**
     * Delete the draft of the activity no request is based on any more.
     *
     * @param  int  $activityId
     * @return void
     * @throws Throwable
     */
    protected function deleteUnusedActivity(int $activityId): void
    {
        $activity = CarePlanActivity::draftFor(Auth::user(), legalEntity())->find($activityId);

        if ($activity !== null && !$activity->hasRequests()) {
            Repository::carePlanActivity()->delete($activity);
        }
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
