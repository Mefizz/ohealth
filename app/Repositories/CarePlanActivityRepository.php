<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Dto\CarePlanActivity\Model as CarePlanActivityData;
use App\Dto\CarePlanActivity\ModelProcessed as CarePlanActivityProcessedData;
use Closure;
use Illuminate\Database\Eloquent\Model;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Models\Employee\Employee;
use InvalidArgumentException;
use Throwable;

class CarePlanActivityRepository extends \App\Repositories\MedicalEvents\BaseRepository
{
    public function __construct(CarePlanActivity $model)
    {
        parent::__construct($model);
    }

    public const array FHIR_RELATIONS = ['carePlan', 'carePlanReference.type.coding', 'authorReferences.type.coding', 'productConcept.coding', 'statusReasonConcept.coding', 'productReferenceIdentifier.type.coding', 'locationIdentifier.type.coding', 'performerIdentifier.type.coding', 'programIdentifier.type.coding', 'quantityQuantity', 'dailyAmountQuantity', 'remainingQuantityQuantity', 'scheduledPeriod', 'reasonConcepts.coding', 'goalConcepts.coding', 'outcomeConcepts.coding', 'reasonReferences.type.coding', 'outcomeReferences.type.coding'];

    /**
     * Store an activity mapped from an eHealth response with its concepts, references, quantities and period.
     * The related records of a stored activity are updated in place.
     *
     * @param  CarePlanActivityData  $data
     * @param  CarePlanActivity  $activity
     * @return CarePlanActivity
     * @throws Throwable
     */
    public function save(CarePlanActivityData $data, CarePlanActivity $activity): CarePlanActivity
    {
        return $this->storageTransaction(function () use ($data, $activity): CarePlanActivity {
            objectMapper()->map($data, $activity);

            $activity->carePlanReference()->associate($this->storeReference($activity->carePlanReference, $data->carePlanReference));
            $activity->productReferenceIdentifier()->associate($this->storeReference($activity->productReferenceIdentifier, $data->productReference));
            $activity->locationIdentifier()->associate($this->storeReference($activity->locationIdentifier, $data->location));
            $activity->performerIdentifier()->associate($this->storeReference($activity->performerIdentifier, $data->performer));
            $activity->programIdentifier()->associate($this->storeReference($activity->programIdentifier, $data->program));
            $activity->productConcept()->associate($this->syncCodeableConcept($activity, $data->productConcept, 'productConcept'));
            $activity->statusReasonConcept()->associate($this->syncCodeableConcept($activity, $data->statusReasonConcept, 'statusReasonConcept'));
            $activity->quantityQuantity()->associate(MedicalEventsRepository::quantity()->sync($activity->quantityQuantity, $data->quantity));
            $activity->dailyAmountQuantity()->associate(MedicalEventsRepository::quantity()->sync($activity->dailyAmountQuantity, $data->dailyAmount));
            $activity->remainingQuantityQuantity()->associate(MedicalEventsRepository::quantity()->sync($activity->remainingQuantityQuantity, $data->remainingQuantity));
            $activity->touch('details_synced_at');

            MedicalEventsRepository::period()->sync(
                $activity,
                $data->periodStart === null ? null : ['start' => $data->periodStart, 'end' => $data->periodEnd],
                'scheduledPeriod'
            );

            $this->syncPivot($activity, 'authorReferences', $this->storeReferences($activity->authorReferences, $data->authorReferences));
            $this->syncPivot($activity, 'reasonReferences', $this->storeReferences($activity->reasonReferences, $data->reasonReferences));
            $this->syncPivot($activity, 'outcomeReferences', $this->storeReferences($activity->outcomeReferences, $data->outcomeReferences));
            $this->syncPivot($activity, 'reasonConcepts', $this->syncCodeableConcepts($activity, $data->reasonConcepts, 'reasonConcepts'));
            $this->syncPivot($activity, 'goalConcepts', $this->syncCodeableConcepts($activity, $data->goalConcepts, 'goalConcepts'));
            $this->syncPivot($activity, 'outcomeConcepts', $this->syncCodeableConcepts($activity, $data->outcomeConcepts, 'outcomeConcepts'));

            return $activity;
        });
    }

    /**
     * Store the draft of an activity together with the draft of the request based on it.
     * Neither is stored when the request can no longer be changed or the activity is being submitted.
     *
     * @template TRequest of Model
     * @param  CarePlanActivityData  $data
     * @param  CarePlanActivity  $activity
     * @param  Closure(): (TRequest|null)  $storeRequest
     * @return TRequest|null
     * @throws Throwable
     */
    public function saveWithRequest(CarePlanActivityData $data, CarePlanActivity $activity, Closure $storeRequest): ?Model
    {
        return $this->storageTransaction(function () use ($data, $activity, $storeRequest): ?Model {
            if ($activity->exists && Repository::carePlan()->hasPendingSubmission($activity)) {
                return null;
            }

            $request = $storeRequest();

            if ($request !== null) {
                $this->save($data, $activity);
            }

            return $request;
        });
    }

    /**
     * Store the activity returned by eHealth, linking it to its care plan and to the local author when it is synchronized.
     *
     * @param  CarePlanActivityDetails  $details
     * @param  CarePlan  $carePlan
     * @return CarePlanActivity
     * @throws Throwable
     */
    public function sync(CarePlanActivityDetails $details, CarePlan $carePlan): CarePlanActivity
    {
        return $this->storageTransaction(function () use ($details, $carePlan): CarePlanActivity {
            $data = objectMapper()->map($details, CarePlanActivityData::class);

            $activity = CarePlanActivity::whereCarePlanId($carePlan->id)
                ->whereUuid($data->uuid)
                ->lockForUpdate()
                ->first() ?? new CarePlanActivity(['care_plan_id' => $carePlan->id]);

            return $this->save($data, $activity->fill([
                'author_id' => Employee::whereUuid($data->authorReferences[0]->identifier->value)->whereLegalEntityId($carePlan->legalEntityId)->value('id'),
            ]))->unsetRelations();
        });
    }

    public function presentForUi(CarePlanActivity $activity): CarePlanActivity
    {
        if ($activity->detailsSyncedAt === null) {
            return $activity;
        }

        $resource = $this->getResource($activity);
        $detail = $resource['detail'];
        $projection = [
            'productReference' => data_get($detail, 'productReference.identifier.value'),
            'productReferenceType' => data_get($detail, 'productReference.identifier.type.coding.0.code'),
            'productCodeableConcept' => data_get($detail, 'productCodeableConcept.coding.0.code'),
            'program' => data_get($detail, 'program.identifier.value'),
            'reasonCode' => data_get($detail, 'reasonCode.0.coding.0.code'),
            'goal' => array_map(static fn (array $concept): string => $concept['coding'][0]['code'], $detail['goal'] ?? []),
            'reasonReference' => array_map(static function (array $reference): string {
                $type = $reference['identifier']['type']['coding'][0]['code'];
                $type = match ($type) {
                    'condition' => 'Condition', 'observation' => 'Observation', 'diagnostic_report' => 'DiagnosticReport', default => $type
                };

                return $type.'/'.$reference['identifier']['value'];
            }, $detail['reasonReference'] ?? []),
            'scheduledPeriodStart' => data_get($detail, 'scheduledPeriod.start'),
            'scheduledPeriodEnd' => data_get($detail, 'scheduledPeriod.end'),
            'statusReason' => data_get($detail, 'statusReason.coding.0.code'),
        ];
        foreach (['quantity', 'dailyAmount', 'remainingQuantity'] as $field) {
            $projection[$field] = data_get($detail, $field.'.value');
            $projection[$field.'System'] = data_get($detail, $field.'.system');
            $projection[$field.'Code'] = data_get($detail, $field.'.code');
        }
        $activity->forceFill($projection)->syncOriginal();

        return $activity;
    }

    public function getResource(int|CarePlanActivity $id): array
    {
        $activity = $id instanceof CarePlanActivity ? $id->loadMissing(self::FHIR_RELATIONS) : CarePlanActivity::with(self::FHIR_RELATIONS)->findOrFail($id);
        if ($activity->detailsSyncedAt === null) {
            throw new InvalidArgumentException('Activity must be synchronized with its details before use.');
        }
        $resource = [];
        $resource['id'] = $activity->uuid;
        $resource['carePlan'] = MedicalEventsRepository::identifier()->toReference($activity->carePlanReference);
        $resource['author'] = $activity->authorReferences->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all();
        $detail = [
            'kind' => $activity->kind,
            'status' => $activity->status,
            'description' => $activity->description,
            'doNotPerform' => $activity->doNotPerform,
            'remainingQuantityType' => $activity->remainingQuantityType,
            'scheduledPeriod' => $activity->scheduledPeriod ? MedicalEventsRepository::period()->toResource($activity->scheduledPeriod) : null,
            'scheduledTiming' => $activity->scheduledTiming,
            'scheduledString' => $activity->scheduledString,
        ];
        foreach (['productCodeableConcept' => 'productConcept', 'statusReason' => 'statusReasonConcept'] as $field => $relation) {
            $detail[$field] = MedicalEventsRepository::codeableConcept()->toResource($activity->{$relation});
        }
        foreach (['productReference' => 'productReferenceIdentifier', 'location' => 'locationIdentifier', 'performer' => 'performerIdentifier', 'program' => 'programIdentifier'] as $field => $relation) {
            $detail[$field] = MedicalEventsRepository::identifier()->toReference($activity->{$relation});
        }
        foreach (['quantity' => 'quantityQuantity', 'dailyAmount' => 'dailyAmountQuantity', 'remainingQuantity' => 'remainingQuantityQuantity'] as $field => $relation) {
            $detail[$field] = MedicalEventsRepository::quantity()->toResource($activity->{$relation});
        }
        foreach (['reasonCode' => 'reasonConcepts', 'goal' => 'goalConcepts'] as $field => $relation) {
            $detail[$field] = $activity->{$relation}->map(fn ($concept): array => MedicalEventsRepository::codeableConcept()->toResource($concept))->all();
        }
        $detail['reasonReference'] = $activity->reasonReferences->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all();
        $resource['detail'] = array_filter($detail, static fn (mixed $value): bool => $value !== null);
        $resource['outcomeReference'] = $activity->outcomeReferences->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all();
        $resource['outcomeCodeableConcept'] = $activity->outcomeConcepts->map(fn ($concept): array => MedicalEventsRepository::codeableConcept()->toResource($concept))->all();

        return $resource;
    }

    public function findById(int $id): ?CarePlanActivity
    {
        $activity = CarePlanActivity::with([...self::FHIR_RELATIONS, 'author.party', 'carePlan.person'])->find($id);

        return $activity ? $this->presentForUi($activity) : null;
    }

    /**
     * Store the change of the activity eHealth has processed without returning its details.
     *
     * @param  CarePlanActivity  $activity
     * @param  CarePlanActivityProcessedData  $data
     * @return void
     * @throws Throwable
     */
    public function storeProcessed(CarePlanActivity $activity, CarePlanActivityProcessedData $data): void
    {
        $this->storageTransaction(function () use ($activity, $data): void {
            $activity->status = $data->status ?? $activity->status;

            if ($data->statusReason !== null) {
                $activity->statusReasonConcept()->associate(
                    $this->syncCodeableConcept($activity, $data->statusReason, 'statusReasonConcept'),
                );
            }

            $activity->save();

            if ($data->outcomeConcepts !== []) {
                $this->syncPivot($activity, 'outcomeConcepts', $this->syncCodeableConcepts($activity, $data->outcomeConcepts, 'outcomeConcepts'));
            }
        });
    }

    /**
     * Delete the activity with its quantities.
     *
     * @param  CarePlanActivity  $activity
     * @return void
     * @throws Throwable
     */
    public function delete(CarePlanActivity $activity): void
    {
        $this->storageTransaction(static function () use ($activity): void {
            $activity->delete();
            $activity->quantityQuantity?->delete();
            $activity->dailyAmountQuantity?->delete();
        });
    }

    public function findOwned(int $carePlanId, int $id): CarePlanActivity
    {
        return $this->presentForUi(CarePlanActivity::whereCarePlanId($carePlanId)->with([...self::FHIR_RELATIONS, 'author.party', 'carePlan.person'])->findOrFail($id));
    }

    public function findForPatient(string $uuid, int $personId, ?int $legalEntityId = null): ?CarePlanActivity
    {
        $activity = CarePlanActivity::whereUuid($uuid)->whereHas('carePlan', function ($query) use ($personId, $legalEntityId): void {
            $query->wherePersonId($personId);
            if ($legalEntityId !== null) {
                $query->whereLegalEntityId($legalEntityId);
            }
        })->with(self::FHIR_RELATIONS)->first();

        return $activity ? $this->presentForUi($activity) : null;
    }

    public function submissionStates(CarePlanActivity $activity): array
    {
        $states = [];
        $records = collect([$activity])->concat($this->linkedDocuments([$activity->uuid], $activity->resolvedKind()));
        foreach ($records as $record) {
            if (!$record instanceof \App\Contracts\SubmittedToEHealth) {
                continue;
            }
            $state = $this->submissionState($record);
            if ($state['id'] === null) {
                continue;
            }
            $states[$record->uuid] = $state + [
                'document' => $record instanceof CarePlanActivity ? __('care-plan.prescriptions') : __('care-plan.document_type_service_referral'),
                'number' => $record instanceof CarePlanActivity ? null : $record->requestNumber,
            ];
        }

        return $states;
    }

    public function linkedDocuments(array $activityUuids, string $kind, bool $forDisplay = false): \Illuminate\Database\Eloquent\Collection
    {
        $model = match ($kind) {
            'medication_request' => \App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest::class,
            'service_request' => \App\Models\MedicalEvents\Sql\ServiceRequestRequest::class,
            'device_request' => \App\Models\MedicalEvents\Sql\DeviceRequestRequest::class,
            default => throw new InvalidArgumentException('Unsupported linked document kind.'),
        };
        $relations = $kind === 'medication_request' ? ['basedOn.type.coding'] : ['employee', 'basedOn.type.coding', 'category', 'priority'];

        $records = $model::with($relations)->whereHas('basedOn', fn ($query) => $query->whereIn('value', $activityUuids))->get();

        return $forDisplay && $kind === 'medication_request'
            ? app(\App\Repositories\MedicalEvents\MedicationRequestRepository::class)->carePlanDocumentsForDisplay($records)
            : $records;
    }
}
