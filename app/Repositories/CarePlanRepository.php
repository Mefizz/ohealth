<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityGetMany;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanGetMany;
use App\Dto\CarePlan\Model as CarePlanData;
use App\Dto\CarePlan\ModelProcessed as CarePlanProcessedData;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Enums\JobStatus;
use App\Models\EhealthLink;
use App\Models\CarePlanActivity;
use App\Models\CarePlan;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Encounter;
use Throwable;
use App\Repositories\MedicalEvents\BaseRepository as MedicalEventsBaseRepository;

class CarePlanRepository extends MedicalEventsBaseRepository
{
    public function __construct(CarePlan $model)
    {
        parent::__construct($model);
    }

    /**
     * Store a care plan mapped from the form or an eHealth response with its concepts, references and period.
     * The related records of a stored care plan are updated in place. The care plan is stored with all its details,
     * so it is marked as synced, unlike a summary from an eHealth list.
     *
     * @param  CarePlanData  $data
     * @param  CarePlan  $carePlan
     * @return CarePlan
     * @throws Throwable
     */
    public function save(CarePlanData $data, CarePlan $carePlan): CarePlan
    {
        return $this->storageTransaction(function () use ($data, $carePlan): CarePlan {
            objectMapper()->map($data, $carePlan);

            $carePlan->categoryConcept()->associate($this->syncCodeableConcept($carePlan, $data->categoryConcept, 'categoryConcept'));
            $carePlan->termsOfServiceConcept()->associate($this->syncCodeableConcept($carePlan, $data->termsOfServiceConcept, 'termsOfServiceConcept'));
            $carePlan->authorReference()->associate($this->storeReference($carePlan->authorReference, $data->authorReference));
            $carePlan->subjectReference()->associate($this->storeReference($carePlan->subjectReference, $data->subjectReference));
            $carePlan->encounterIdentifier()->associate($this->storeReference($carePlan->encounterIdentifier, $data->encounterIdentifier));
            $carePlan->managingOrganization()->associate($this->storeReference($carePlan->managingOrganization, $data->managingOrganization));
            $carePlan->basedOn()->associate($this->storeReference($carePlan->basedOn, $data->basedOn));
            $carePlan->partOf()->associate($this->storeReference($carePlan->partOf, $data->partOf));
            $carePlan->statusReasonConcept()->associate($this->syncCodeableConcept($carePlan, $data->statusReasonConcept, 'statusReasonConcept'));
            $carePlan->touch('details_synced_at');

            MedicalEventsRepository::period()->sync($carePlan, ['start' => $data->periodStart, 'end' => $data->periodEnd], 'effectivePeriod');

            $this->syncPivot($carePlan, 'supportingInfoReferences', $this->storeReferences($carePlan->supportingInfoReferences, $data->supportingInfoReferences));
            $this->syncPivot($carePlan, 'contributors', $this->storeReferences($carePlan->contributors, $data->contributors));

            return $carePlan;
        });
    }

    /**
     * Store the whole care plan returned by eHealth, linking it to the local author and encounter when they are synchronized.
     * eHealth does not keep the additional info, so the stored one is left as it is.
     *
     * @param  CarePlanDetails  $details
     * @param  int  $personId
     * @param  int  $legalEntityId
     * @return CarePlan
     * @throws Throwable
     */
    public function sync(CarePlanDetails $details, int $personId, int $legalEntityId): CarePlan
    {
        return $this->storageTransaction(function () use ($details, $personId, $legalEntityId): CarePlan {
            $data = objectMapper()->map($details, CarePlanData::class);

            $carePlan = CarePlan::wherePersonId($personId)
                ->whereLegalEntityId($legalEntityId)
                ->whereUuid($data->uuid)
                ->lockForUpdate()
                ->first() ?? new CarePlan(['person_id' => $personId, 'legal_entity_id' => $legalEntityId]);

            $data->context = $carePlan->context;

            return $this->save($data, $carePlan->fill([
                'author_id' => Employee::whereUuid($data->authorReference->identifier->value)->whereLegalEntityId($legalEntityId)->value('id'),
                'encounter_id' => Encounter::whereUuid($data->encounterIdentifier->identifier->value)->value('id'),
            ]))->unsetRelations();
        });
    }

    /**
     * Store the change of the care plan eHealth has processed without returning its details.
     *
     * @param  CarePlan  $carePlan
     * @param  CarePlanProcessedData  $data
     * @return void
     * @throws Throwable
     */
    public function storeProcessed(CarePlan $carePlan, CarePlanProcessedData $data): void
    {
        $this->storageTransaction(function () use ($carePlan, $data): void {
            $carePlan->status = $data->status ?? $carePlan->status;

            if ($data->statusReason !== null) {
                $carePlan->statusReasonConcept()->associate(
                    $this->syncCodeableConcept($carePlan, $data->statusReason, 'statusReasonConcept'),
                );
            }

            $carePlan->save();
        });
    }

    /**
     * Delete a draft, which is stored locally only, together with its draft activities.
     *
     * @param  CarePlan  $carePlan
     * @return void
     * @throws Throwable
     */
    public function deleteDraft(CarePlan $carePlan): void
    {
        $this->storageTransaction(static fn (): ?bool => $carePlan->delete());
    }

    /**
     * Store the care plans of an eHealth list. A list holds only a part of the fields, so a care plan stored with all
     * its details gets only the status, and a new one is not marked as synced.
     *
     * @param  CarePlanGetMany  $carePlans
     * @param  int  $personId
     * @param  int  $legalEntityId
     * @return void
     */
    public function syncSummaries(CarePlanGetMany $carePlans, int $personId, int $legalEntityId): void
    {
        foreach ($carePlans as $summary) {
            $carePlan = CarePlan::firstOrNew([
                'person_id' => $personId,
                'legal_entity_id' => $legalEntityId,
                'uuid' => $summary->get('id'),
            ]);

            $carePlan->status = $summary->get('status');

            if ($carePlan->detailsSyncedAt === null) {
                $carePlan->title = $summary->get('title') ?? ($carePlan->title ?? $summary->get('id'));
                $carePlan->requisition = $summary->get('requisition');
            }

            $carePlan->save();
        }
    }

    /**
     * Store the whole care plan returned by eHealth together with its activities,
     * finishing the submissions whose result the returned statuses confirm.
     *
     * @param  CarePlanDetails  $details
     * @param  CarePlanActivityGetMany  $activities
     * @param  int  $personId
     * @param  int  $legalEntityId
     * @return CarePlan
     * @throws Throwable
     */
    public function syncWithActivities(CarePlanDetails $details, CarePlanActivityGetMany $activities, int $personId, int $legalEntityId): CarePlan
    {
        return $this->storageTransaction(function () use ($details, $activities, $personId, $legalEntityId): CarePlan {
            $carePlan = $this->sync($details, $personId, $legalEntityId);

            foreach ($activities as $activityDetails) {
                $activity = Repository::carePlanActivity()->sync($activityDetails, $carePlan);
                $this->reconcileSubmissionFromResource($activity, $activityDetails->all(), 'detail.status');
            }

            $this->reconcileSubmissionFromResource($carePlan, $details->all());

            return $carePlan->unsetRelations();
        });
    }

    public function hasPendingSubmission(CarePlan|CarePlanActivity $record): bool
    {
        return $record->ehealthLinks()->where('status', JobStatus::PENDING->value)->exists();
    }

    /**
     * Mark the care plan or the activity as submitted before it is sent to eHealth.
     *
     * @param  CarePlan|CarePlanActivity  $record
     * @param  array  $changes
     * @param  array  $operationContext  Data the result of the submission is processed with
     * @return EhealthLink|null  Null when the previous submission is not finished yet
     * @throws Throwable
     */
    public function beginSubmission(CarePlan|CarePlanActivity $record, array $changes, array $operationContext = []): ?EhealthLink
    {
        return $this->storageTransaction(function () use ($record, $changes, $operationContext): ?EhealthLink {
            $record = $record->newQuery()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($this->hasPendingSubmission($record)) {
                return null;
            }

            return RemoteEHealthLinksProcessing::startSubmission($record, [
                'changes' => $changes,
                'resource' => $record instanceof CarePlan
                    ? ['id' => $record->uuid, 'status' => $record->status]
                    : ['id' => $record->uuid, 'detail' => ['status' => $record->status]],
                'operationContext' => $operationContext,
            ]);
        });
    }
}
