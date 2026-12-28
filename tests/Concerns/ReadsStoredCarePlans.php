<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use InvalidArgumentException;

/**
 * Reads the stored records back in the structure of the eHealth resources.
 */
trait ReadsStoredCarePlans
{
    private const array PLAN_RELATIONS = ['subjectReference.type.coding', 'statusReasonConcept.coding', 'categoryConcept.coding', 'termsOfServiceConcept.coding', 'authorReference.type.coding', 'basedOn.type.coding', 'partOf.type.coding', 'encounterIdentifier.type.coding', 'careManager.type.coding', 'managingOrganization.type.coding', 'effectivePeriod', 'supportingInfoReferences.type.coding', 'contributors.type.coding'];

    /**
     * Care plan stored with its details.
     *
     * @param  int|CarePlan  $id
     * @return array
     */
    protected function storedCarePlanResource(int|CarePlan $id): array
    {
        $plan = $id instanceof CarePlan ? $id->loadMissing(self::PLAN_RELATIONS) : CarePlan::with(self::PLAN_RELATIONS)->findOrFail($id);
        if ($plan->detailsSyncedAt === null) {
            throw new InvalidArgumentException('Care Plan must be synchronized with its details before use.');
        }
        $resource = [
            'id' => $plan->uuid,
            'status' => $plan->status,
            'title' => $plan->title,
            'intent' => $plan->intent,
            'context' => $plan->context,
            'informWith' => $plan->informWith ? ['authMethodId' => $plan->informWith] : null,
            'statusReason' => MedicalEventsRepository::codeableConcept()->toResource($plan->statusReasonConcept),
            'description' => $plan->description,
            'note' => $plan->note,
            'addresses' => $plan->addresses ?? [],
            'requisition' => $plan->requisition,
            'period' => $plan->effectivePeriod ? MedicalEventsRepository::period()->toResource($plan->effectivePeriod) : null,
            'supportingInfo' => $plan->supportingInfoReferences->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all(),
            'contributor' => $plan->contributors->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all(),
        ];
        foreach (['category' => 'categoryConcept', 'termsOfService' => 'termsOfServiceConcept'] as $field => $relation) {
            $resource[$field] = MedicalEventsRepository::codeableConcept()->toResource($plan->{$relation});
        }
        foreach (['author' => 'authorReference', 'basedOn' => 'basedOn', 'partOf' => 'partOf', 'encounter' => 'encounterIdentifier', 'careManager' => 'careManager', 'managingOrganization' => 'managingOrganization', 'subject' => 'subjectReference'] as $field => $relation) {
            $resource[$field] = MedicalEventsRepository::identifier()->toReference($plan->{$relation});
        }

        return array_filter($resource, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Activity stored with its details.
     *
     * @param  int|CarePlanActivity  $id
     * @return array
     */
    protected function storedActivityResource(int|CarePlanActivity $id): array
    {
        $activity = $id instanceof CarePlanActivity ? $id->loadMissing(CarePlanActivity::DETAIL_RELATIONS) : CarePlanActivity::with(CarePlanActivity::DETAIL_RELATIONS)->findOrFail($id);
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
}
