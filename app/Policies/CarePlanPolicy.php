<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CarePlanStatus;
use App\Enums\JobStatus;
use App\Enums\Person\EncounterStatus;
use App\Models\CarePlan;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\Person\Person;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class CarePlanPolicy
{
    public function sync(User $user): Response
    {
        return $user->can('care_plan:read') && $user->activeEmployee() !== null
            ? Response::allow()
            : Response::deny(__('care-plan.sync_access_denied'));
    }

    /**
     * Determine whether the user can view the care plan.
     */
    public function view(User $user, CarePlan $carePlan): Response
    {
        if ($user->cannot('care_plan:read')) {
            return Response::denyWithStatus(404);
        }

        if ((int) $carePlan->legalEntityId !== (int) legalEntity()?->id) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Sign, cancel, complete, or issue requests on an already stored plan.
     * Distinct from update(): eHealth keeps a signed plan in `new` until the first activity.
     */
    public function manage(User $user, CarePlan $carePlan): Response
    {
        if ($user->cannot('care_plan:write')) {
            return Response::denyWithStatus(404);
        }

        if ((int) $carePlan->legalEntityId !== (int) legalEntity()?->id) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /** A plan's registration does not itself grant patient access for prescribing. */
    public function manageActivities(User $user, CarePlan $carePlan): Response
    {
        $permission = $this->manage($user, $carePlan);
        if ($permission->denied()) {
            return $permission;
        }
        $legalEntity = legalEntity();
        $employee = $user->getCarePlanWriterEmployee($carePlan->termsOfServiceCode());
        $status = CarePlanStatus::fromStored($carePlan->status);
        if ($employee === null || $legalEntity === null || $status === CarePlanStatus::DRAFT || $status->isTerminal()) {
            return Response::deny(__('care-plan.prescribing_patient_access_required'));
        }
        $repository = app(\App\Repositories\CarePlanRepository::class);
        if (app(\App\Services\MedicalEvents\CarePlanApprovalService::class)->skipsPatientOtp($carePlan, $legalEntity)
            || $repository->hasGrantedApproval($carePlan, $employee->uuid)) {
            return Response::allow();
        }

        return Response::deny(__('care-plan.prescribing_patient_access_required'));
    }

    /**
     * Determine whether the user can create care plan.
     * A care plan based on an encounter needs a finished encounter the user may view as a record of the patient,
     * including a record of a person or preperson merged into the patient.
     *
     * @param  User  $user
     * @param  Encounter|null  $encounter  Encounter the care plan is based on
     * @param  Person|null  $patient
     * @return Response
     */
    public function create(User $user, ?Encounter $encounter = null, ?Person $patient = null): Response
    {
        if ($user->cannot('care_plan:write')) {
            return Response::deny(__('care-plan.no_permission_create'));
        }

        if ($encounter !== null && (
            $patient === null
            || $encounter->status !== EncounterStatus::FINISHED
            || $user->cannot('view', [$encounter, $patient])
        )) {
            return Response::denyWithStatus(404);
        }

        return Response::allow();
    }

    /**
     * Determine whether the user can edit the care plan. Only a draft is editable, unless it is waiting for eHealth
     * to process its submission. A draft stored before its details were kept as related records has to be converted first.
     *
     * @param  User  $user
     * @param  CarePlan  $carePlan
     * @return Response
     */
    public function update(User $user, CarePlan $carePlan): Response
    {
        if ($user->cannot('care_plan:write')
            || $carePlan->legalEntityId !== legalEntity()->id
            || CarePlanStatus::fromStored($carePlan->status) !== CarePlanStatus::DRAFT
            || $carePlan->ehealthLinks()->whereStatus(JobStatus::PENDING->value)->exists()) {
            return Response::denyWithStatus(404);
        }

        return $carePlan->requiresFhirImport() || $carePlan->encounterId === null
            ? Response::deny(__('care-plan.draft_backfill_required'))
            : Response::allow();
    }

    /**
     * Determine whether the user can cancel the care plan.
     *
     * @param  User  $user
     * @param  CarePlan  $carePlan
     * @return Response
     */
    public function cancel(User $user, CarePlan $carePlan): Response
    {
        return CarePlan::whereKey($carePlan->id)->cancellableBy($user, legalEntity())->exists()
            ? Response::allow()
            : Response::denyWithStatus(404);
    }

    /**
     * Determine whether the user can complete the care plan.
     *
     * @param  User  $user
     * @param  CarePlan  $carePlan
     * @return Response
     */
    public function complete(User $user, CarePlan $carePlan): Response
    {
        return CarePlan::whereKey($carePlan->id)->completableBy($user, legalEntity())->exists()
            ? Response::allow()
            : Response::denyWithStatus(404);
    }
}
