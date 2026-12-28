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
use App\Repositories\MedicalEvents\BaseRepository;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Models\Employee\Employee;
use Throwable;

class CarePlanActivityRepository extends BaseRepository
{
    public function __construct(CarePlanActivity $model)
    {
        parent::__construct($model);
    }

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
}
