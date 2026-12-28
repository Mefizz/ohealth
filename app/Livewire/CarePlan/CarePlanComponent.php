<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Dto\CarePlanActivity\Ground;
use App\Enums\CarePlanStatus;
use App\Enums\ResourceType;
use App\Jobs\CarePlanFullSync;
use App\Models\CarePlan;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Observation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Page of a care plan or of its activity.
 */
abstract class CarePlanComponent extends Component
{
    #[Locked]
    public int $carePlanId;

    /**
     * ID of the batch that synchronizes the care plan.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $planSyncBatchId = null;

    /**
     * Care plan of the legal entity shown on the page.
     *
     * @return CarePlan
     */
    #[Computed]
    public function carePlan(): CarePlan
    {
        return CarePlan::readableFor(Auth::user(), legalEntity())
            ->whereLegalEntityId(legalEntity()->id)
            ->withPageRelations()
            ->findOrFail($this->carePlanId);
    }

    /**
     * Whether the user can add activities to the care plan and close them.
     *
     * @return bool
     */
    #[Computed]
    public function canManageActivities(): bool
    {
        return !$this->carePlan->requiresFhirImport()
            && Auth::user()->getCarePlanWriterEmployee() !== null
            && CarePlan::whereKey($this->carePlanId)->activitiesManageableBy(Auth::user(), legalEntity())->exists();
    }

    /**
     * Whether the care plan is finished and can no longer be changed.
     *
     * @return bool
     */
    #[Computed]
    public function isTerminalCarePlan(): bool
    {
        return CarePlanStatus::fromStored($this->carePlan->status)->isTerminal();
    }

    /**
     * Show the care plan with the changed approvals.
     *
     * @return void
     */
    #[On('care-plan-approvals-changed')]
    public function onCarePlanApprovalsChanged(): void
    {
        $this->refreshCarePlan();
    }

    /**
     * Synchronize the care plan with its activities and approvals in the queue.
     *
     * @return void
     */
    public function sync(): void
    {
        if (empty($this->carePlan->uuid)) {
            Session::flash('error', __('care-plan.care_plan_not_synced'));

            return;
        }

        if ($this->planSyncBatchId !== null) {
            $this->checkPlanSyncStatus();

            return;
        }
        $token = session()->get(config('ehealth.api.oauth.bearer_token'));
        if (!is_string($token) || $token === '') {
            Session::flash('error', __('care-plan.sync_session_expired'));

            return;
        }
        $batch = Bus::batch([new CarePlanFullSync(
            legalEntity(),
            standalone: true,
            resourceUuid: $this->carePlan->uuid,
            patientContext: [
                'patient_uuid' => $this->carePlan->person->uuid,
                'person_id' => $this->carePlan->personId,
                'patient_care_plan_registry' => true,
                'care_plan_approvals' => true,
            ],
        )])
            ->withOption('legal_entity_id', legalEntity()->id)
            ->withOption('patient_uuid', $this->carePlan->person->uuid)
            ->withOption('person_id', $this->carePlan->personId)
            ->withOption('patient_care_plan_registry', true)
            ->withOption('care_plan_approvals', true)
            ->withOption('sync_entity', LegalEntity::ENTITY_CARE_PLAN)
            ->withOption('token', Crypt::encryptString($token))
            ->withOption('user', Auth::user())
            ->name(CarePlanFullSync::BATCH_NAME)->onQueue('sync')->dispatch();
        $this->planSyncBatchId = $batch->id;
        Session::flash('info', __('care-plan.sync_processing'));
    }

    /**
     * Show the result of the synchronization once it is finished.
     *
     * @return void
     */
    public function checkPlanSyncStatus(): void
    {
        if ($this->planSyncBatchId === null) {
            return;
        }
        $batch = Bus::findBatch($this->planSyncBatchId);
        if ($batch !== null && !$batch->finished() && !$batch->cancelled()) {
            return;
        }
        $this->planSyncBatchId = null;
        $this->refreshCarePlan();
        $this->dispatch('refreshApprovals');
        if ($batch !== null && (int) Cache::get('care-plan-sync-denied:' . $batch->id, 0) > 0) {
            Session::flash('warning', __('care-plan.sync_partial_access', [
                'count' => (int) Cache::get('care-plan-sync-denied:' . $batch->id, 0),
            ]));

            return;
        }
        Session::flash(
            $batch !== null && !$batch->hasFailures() && !$batch->cancelled() ? 'success' : 'error',
            __($batch !== null && !$batch->hasFailures() && !$batch->cancelled() ? 'care-plan.data_synced' : 'care-plan.sync_error')
        );
    }

    /**
     * Stored medical records of the patient the references point to, by their types and UUIDs.
     *
     * @param  list<array{uuid: string, type: string}>  $references
     * @return array<string, array<string, Ground>>
     */
    protected function storedGrounds(array $references): array
    {
        $personId = $this->carePlan->personId;
        $uuids = array_column($references, 'uuid');

        return array_map(
            static fn(Collection $records): array => $records
                ->map(static fn(Model $record): Ground => objectMapper()->map($record, Ground::class))
                ->keyBy('uuid')
                ->all(),
            [
                ResourceType::CONDITION->value => Condition::wherePersonId($personId)->whereIn('uuid', $uuids)->with('code.coding.icd10')->get(),
                ResourceType::DIAGNOSTIC_REPORT->value => DiagnosticReport::wherePersonId($personId)->whereIn('uuid', $uuids)->with('code')->get(),
                ResourceType::OBSERVATION->value => Observation::wherePersonId($personId)->whereIn('uuid', $uuids)->with('code')->get(),
            ],
        );
    }

    /**
     * Read the care plan again after it was changed.
     *
     * @return void
     */
    protected function refreshCarePlan(): void
    {
        unset($this->carePlan, $this->canManageActivities, $this->isTerminalCarePlan);
    }
}
