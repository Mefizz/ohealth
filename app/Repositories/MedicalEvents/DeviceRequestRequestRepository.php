<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Dto\DeviceRequest\Model as DeviceRequestData;
use App\Enums\Person\ServiceRequestStatus;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\CarePlanActivity;
use App\Models\EhealthLink;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Observation;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Concerns\ResolvesRequestFhirRefs;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * @property DeviceRequestRequest $model
 */
class DeviceRequestRequestRepository extends BaseRepository
{
    use ResolvesRequestFhirRefs;

    /**
     * Table with the attempts to send the SMS about a device request again.
     */
    protected const string SMS_ATTEMPTS_TABLE = 'device_request_sms_resends';

    public function __construct(DeviceRequestRequest $model)
    {
        parent::__construct($model);
    }

    public function requestNumbersByUuids(int $personId, array $uuids): array
    {
        return $this->model->newQuery()
            ->wherePersonId($personId)
            ->whereIn('uuid', $uuids)
            ->pluck('request_number', 'uuid')
            ->all();
    }

    /** Submitted patient records that may be referenced as a prescribing reason. */
    public function reasonOptions(Person $person): array
    {
        $submittedEncounters = Encounter::forPatient($person)->whereStatus('finished')->pluck('uuid');
        $submittedReports = DiagnosticReport::forPatient($person)->whereStatus('final')->pluck('uuid');
        $records = [
            'condition' => Condition::forPatient($person)->notInDraftEncounter($person)
                ->where('verification_status', '!=', 'entered_in_error')->with('code.coding'),
            'observation' => Observation::forPatient($person)->notInDraftEncounter($person)->notInDraftDiagnosticReport($person)
                ->whereStatus('valid')->with('code.coding'),
            'diagnostic_report' => DiagnosticReport::forPatient($person)->whereStatus('final')->with('code'),
        ];
        $options = [];
        foreach ($records as $type => $query) {
            if ($type !== 'diagnostic_report') {
                // Accepted encounter packages may not populate timestamps on every nested record.
                $query->where(function ($submitted) use ($submittedEncounters, $submittedReports, $type): void {
                    $submitted->whereNotNull('ehealth_inserted_at')->orWhereHas(
                        'context',
                        fn($identifier) => $identifier->whereIn('value', $submittedEncounters),
                    );
                    if ($type === 'observation') {
                        $submitted->orWhereHas('diagnosticReport', fn($identifier) => $identifier->whereIn('value', $submittedReports));
                    }
                });
            }
            $options[$type] = $query->orderByDesc('id')->get()
                ->mapWithKeys(function ($record) use ($type): array {
                    $name = $type === 'diagnostic_report'
                        ? ($record->code?->displayValue ?: $record->code?->value)
                        : ($record->code?->text ?: $record->code?->coding->first()?->code);
                    if ($type === 'condition') {
                        $code = $record->codeString;
                        $description = $record->codeDisplay;
                        if (!$description || $description === $code) {
                            $description = $record->code?->text ?: $record->code?->coding->first()?->display;
                        }
                        $name = trim(($code ?? '') . ($description && $description !== $code ? ' — ' . $description : ''));
                    }
                    $date = $type === 'condition' ? $record->onsetDate : $record->issued;

                    return [$record->uuid => trim(($name ?: __('device-requests.reason_types.' . $type)) . ' · ' . formatDisplayDate($date ?: ''))];
                })->all();
        }

        return $options;
    }

    /**
     * Store the device request mapped from the form or an eHealth response along with its references.
     *
     * @param  DeviceRequestData  $data
     * @param  DeviceRequestRequest  $record
     * @return DeviceRequestRequest
     * @throws Throwable
     */
    public function save(DeviceRequestData $data, DeviceRequestRequest $record): DeviceRequestRequest
    {
        return $this->storageTransaction(function () use ($data, $record): DeviceRequestRequest {
            objectMapper()->map($data, $record);

            $record->requestPayload = $data->requestPayload ?? $record->requestPayload;
            $record->remoteDetails = $data->remoteDetails ?? $record->remoteDetails;
            $record->intent()->associate(Coding::firstOrCreate(['system' => self::REQUEST_INTENT_SYSTEM, 'code' => $data->intentCode]));
            $record->priority()->associate($data->priorityCode === null ? null : CodeableConcept::firstOrCreate(['text' => $data->priorityCode]));
            $record->basedOn()->associate($this->storeReference($record->basedOn, $data->basedOnReference));
            $record->context()->associate($this->storeReference($record->context, $data->contextReference));
            $record->save();

            return $record;
        });
    }

    /**
     * Store the device request as eHealth keeps it, which also finishes the submission it confirms.
     *
     * @param  DeviceRequestDetails  $details
     * @param  Person  $person
     * @return DeviceRequestRequest
     * @throws InvalidArgumentException  When the device request belongs to another patient or its author is not known
     * @throws Throwable
     */
    public function sync(DeviceRequestDetails $details, Person $person): DeviceRequestRequest
    {
        return $this->storageTransaction(function () use ($details, $person): DeviceRequestRequest {
            $data = objectMapper()->map($details, DeviceRequestData::class);
            $record = $this->model->newQuery()->whereUuid($data->uuid)->lockForUpdate()->first()
                ?? new DeviceRequestRequest(['person_id' => $person->id]);

            if ($record->personId !== $person->id || $data->patientUuid !== $person->uuid) {
                throw new InvalidArgumentException(__('care-plan.document_context_unavailable'));
            }

            $record->employeeId = Employee::whereUuid($data->requesterUuid)->value('id') ?? $record->employeeId;

            if ($record->employeeId === null) {
                throw new InvalidArgumentException(__('device-requests.validation.requester_not_synced'));
            }

            $this->save($data, $record);
            $this->reconcileSubmissionFromResource($record, $details->except('urgent')->all());

            return $record->unsetRelations();
        });
    }

    /**
     * Delete the draft along with its references.
     *
     * @param  DeviceRequestRequest  $record
     * @return void
     * @throws Throwable
     */
    public function delete(DeviceRequestRequest $record): void
    {
        $this->storageTransaction(function () use ($record): void {
            $references = new Collection(array_filter([$record->basedOn, $record->context]));

            $record->delete();
            $this->deleteReferences($references);
        });
    }

    /**
     * Run the change on the locked device request of the patient.
     *
     * @param  int  $personId
     * @param  int  $deviceRequestId
     * @param  Closure(DeviceRequestRequest): (DeviceRequestRequest|null)  $edit
     * @return DeviceRequestRequest|null
     * @throws Throwable
     */
    public function withLockedRequest(int $personId, int $deviceRequestId, Closure $edit): ?DeviceRequestRequest
    {
        return $this->storageTransaction(
            fn(): ?DeviceRequestRequest => $edit(
                $this->model->newQuery()->wherePersonId($personId)->lockForUpdate()->findOrFail($deviceRequestId),
            ),
        );
    }

    /**
     * Quantity taken by the device requests based on the activity.
     *
     * @param  string  $activityUuid
     * @param  list<string>  $excludedStatuses
     * @param  string|null  $exceptUuid  UUID of the device request left out
     * @return float
     */
    public function issuedCarePlanQuantity(string $activityUuid, array $excludedStatuses, ?string $exceptUuid = null): float
    {
        return (float) $this->model->newQuery()
            ->whereHas('basedOn', static fn(Builder $identifier): Builder => $identifier->whereValue($activityUuid))
            ->whereNotIn('status', $excludedStatuses)
            ->when($exceptUuid, static fn(Builder $requests, string $uuid): Builder => $requests->where('uuid', '!=', $uuid))
            ->sum('quantity');
    }

    /**
     * Mark the device request as submitted before it is sent to eHealth, unless the last result is still unknown.
     *
     * @param  DeviceRequestRequest  $record
     * @param  array{status: string}  $changes
     * @param  string  $requiredScope
     * @param  array  $operationContext
     * @return EhealthLink
     * @throws ValidationException|Throwable
     */
    public function beginSubmission(
        DeviceRequestRequest $record,
        array $changes,
        string $requiredScope = 'device_request:write',
        array $operationContext = [],
    ): EhealthLink {
        return $this->storageTransaction(function () use ($record, $changes, $requiredScope, $operationContext): EhealthLink {
            $record = $this->model->newQuery()->whereKey($record->id)->lockForUpdate()->firstOrFail();

            if ($record->isSubmissionPending()) {
                throw ValidationException::withMessages(['submission' => __('care-plan.submission_pending')]);
            }

            return RemoteEHealthLinksProcessing::startSubmission($record, [
                'resource' => ['id' => $record->uuid, 'status' => $record->status],
                'changes' => $changes,
                'requiredScope' => $requiredScope,
                'operationContext' => $operationContext,
                'legalEntityId' => legalEntity()->id,
            ]);
        });
    }

    /**
     * Store the attempt to send the SMS about the device request again, which can be done once.
     *
     * @param  string  $uuid
     * @param  string  $personUuid
     * @return bool  False when the attempt has already been made
     */
    public function storeSmsAttempt(string $uuid, string $personUuid): bool
    {
        return DB::table(self::SMS_ATTEMPTS_TABLE)->insertOrIgnore([
            'device_request_uuid' => $uuid,
            'person_uuid' => $personUuid,
            'attempted_at' => CarbonImmutable::now(),
        ]) === 1;
    }

    /**
     * Delete the attempt eHealth has rejected, so the SMS can be sent again.
     *
     * @param  string  $uuid
     * @return void
     */
    public function deleteSmsAttempt(string $uuid): void
    {
        DB::table(self::SMS_ATTEMPTS_TABLE)->where('device_request_uuid', $uuid)->delete();
    }

    /**
     * Store that eHealth has sent the SMS about the device request.
     *
     * @param  DeviceRequestRequest  $record
     * @return void
     */
    public function markSmsAsResent(DeviceRequestRequest $record): void
    {
        DB::table(self::SMS_ATTEMPTS_TABLE)
            ->where('device_request_uuid', $record->uuid)
            ->update(['confirmed_at' => CarbonImmutable::now()]);
        $record->update(['smsResentAt' => CarbonImmutable::now()]);
    }

    /**
     * @param  array{
     *     status?: string|null,
     *     started_at_from?: string|null,
     *     started_at_to?: string|null,
     *     ended_at_from?: string|null,
     *     ended_at_to?: string|null
     * }  $filters
     * @return list<array<string, mixed>>
     */
    public function searchByPersonId(int $personId, array $filters = []): array
    {
        $query = $this->model
            ->newQuery()
            ->with(['basedOn', 'context', 'category', 'priority'])
            ->where('person_id', $personId);

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->whereRaw('LOWER(status) = ?', [strtolower($status)]);
        }

        if (!empty($filters['started_at_from'])) {
            $query->whereDate('started_at', '>=', $filters['started_at_from']);
        }
        if (!empty($filters['started_at_to'])) {
            $query->whereDate('started_at', '<=', $filters['started_at_to']);
        }
        if (!empty($filters['ended_at_from'])) {
            $query->whereDate('ended_at', '>=', $filters['ended_at_from']);
        }
        if (!empty($filters['ended_at_to'])) {
            $query->whereDate('ended_at', '<=', $filters['ended_at_to']);
        }

        $requests = $query
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->get();

        $activityUuids = $requests
            ->map(fn($r) => $r->basedOn?->value)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $carePlanIdsByActivityUuid = $activityUuids === []
            ? []
            : CarePlanActivity::query()
                ->whereIn('uuid', $activityUuids)
                ->get(['id', 'uuid', 'care_plan_id'])
                ->keyBy('uuid')
                ->all();

        $encounterUuids = $requests
            ->map(fn($r) => $r->context?->value)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $encounterIdsByUuid = $encounterUuids === []
            ? []
            : Encounter::query()
                ->whereIn('uuid', $encounterUuids)
                ->pluck('id', 'uuid')
                ->all();

        return $requests
            ->map(fn(DeviceRequestRequest $request): array => $this->toPatientRegistryRow(
                $request,
                $carePlanIdsByActivityUuid,
                $encounterIdsByUuid,
            ))
            ->all();
    }

    /**
     * @param  array<string, object>  $carePlanIdsByActivityUuid
     * @param  array<string, int>  $encounterIdsByUuid
     * @return array<string, mixed>
     */
    public function toPatientRegistryRow(
        DeviceRequestRequest $request,
        array $carePlanIdsByActivityUuid = [],
        array $encounterIdsByUuid = [],
    ): array {
        $status = strtolower((string) $request->status);
        $startedAt = $request->startedAt;
        $endedAt = $request->endedAt;
        $qty = $request->quantity;
        $qtyLabel = $qty !== null && $qty !== ''
            ? rtrim(rtrim(number_format((float) $qty, 2, '.', ''), '0'), '.')
            : '';

        $category = strtolower((string) ($request->category?->text ?? ''));
        $categoryKey = 'care-plan.referral_category.' . $category;
        $categoryLabel = $category !== '' && Lang::has($categoryKey)
            ? __($categoryKey)
            : ($category !== '' ? $category : '—');

        $priority = strtolower((string) ($request->priority?->text ?? ''));
        $priorityKey = 'care-plan.referral_priority.' . $priority;
        $priorityLabel = $priority !== '' && Lang::has($priorityKey)
            ? __($priorityKey)
            : ($priority !== '' ? $priority : '—');

        $deviceId = (string) ($request->deviceId ?? '');
        $itemName = $deviceId !== '' && preg_match('/^[0-9a-f-]{36}$/i', $deviceId) !== 1
            ? $deviceId
            : 'Медичний виріб';

        $activityUuid = $request->basedOn?->value;
        $encounterUuid = $request->context?->value;
        $activityData = $activityUuid ? ($carePlanIdsByActivityUuid[$activityUuid] ?? null) : null;
        $activityId = $activityData ? $activityData->id : null;
        $carePlanId = $activityData ? $activityData->care_plan_id : null;
        $encounterId = $encounterUuid ? ($encounterIdsByUuid[$encounterUuid] ?? null) : null;

        $basisLabel = match (true) {
            $activityId !== null && $activityId > 0 => 'План лікування',
            $encounterId !== null && $encounterId > 0 => 'Взаємодія',
            default => '—',
        };

        $periodLabel = '—';
        if ($startedAt !== null && $endedAt !== null) {
            $periodLabel = $startedAt->format('d.m.Y') . ' — ' . $endedAt->format('d.m.Y');
        } elseif ($startedAt !== null) {
            $periodLabel = 'з ' . $startedAt->format('d.m.Y');
        }

        $draftStatuses = [
            ServiceRequestStatus::DRAFT->value,
            ServiceRequestStatus::NEW->value,
        ];

        $programId = trim((string) ($request->programId ?? ''));
        $programName = ($programId === '' || preg_match('/^[0-9a-f-]{36}$/i', $programId) === 1)
            ? '—'
            : $programId;

        return [
            'id' => $request->id,
            'deviceId' => $deviceId,
            'deviceSelectionType' => preg_match('/^[0-9a-f-]{36}$/i', $deviceId) === 1 ? 'model' : 'type',
            'quantityValue' => $qty !== null && $qty !== '' ? (int) $qty : null,
            'programId' => $programId !== '' ? $programId : null,
            'uuid' => (string) $request->uuid,
            'kind' => 'device_request',
            'requestNumber' => trim((string) ($request->requestNumber ?? '')),
            'status' => (string) $request->status,
            'statusLabel' => ServiceRequestStatus::labelFor($status),
            'statusBadge' => ServiceRequestStatus::colorFor($status),
            'itemName' => $itemName,
            'quantity' => $qtyLabel !== '' ? $qtyLabel : '—',
            'startedAt' => $startedAt?->toDateString(),
            'endedAt' => $endedAt?->toDateString(),
            'periodLabel' => $periodLabel,
            'programName' => $programName,
            'categoryLabel' => $categoryLabel,
            'priorityLabel' => $priorityLabel,
            'note' => (string) ($request->note ?? ''),
            'patientInstruction' => '',
            'basisLabel' => $basisLabel,
            'encounterId' => $encounterId,
            'activityId' => $activityId,
            'carePlanId' => $carePlanId,
            'canSign' => in_array($status, $draftStatuses, true),
            'canOperate' => $status === ServiceRequestStatus::ACTIVE->value,
            'canRecall' => false,
            'canCancel' => $status === ServiceRequestStatus::ACTIVE->value,
        ];
    }

    public function saveStatus(DeviceRequestRequest $record, string $status): void
    {
        $record->status = $status;
        $record->save();
    }
}
