<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Concerns;

use App\Enums\CarePlanStatus;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use App\Services\MedicalEvents\CarePlanActivityEHealthGuard;
use App\Services\MedicalEvents\DeviceRequestLifecycleService;
use App\Services\MedicalEvents\MedicalRequestOwnership;
use App\Services\MedicalEvents\ReferralRequestLifecycleService;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use RuntimeException;
use Throwable;

trait ManagesCarePlanReferrals
{
    /**
     * Open the page issuing the electronic prescription of a medical device for the activity.
     *
     * @param  int  $activityId
     * @return void
     */
    public function openDeviceRequestForm(int $activityId): void
    {
        $this->authorizeCarePlanActivityWrite();

        try {
            $activity = $this->ownedActivity($activityId);
        } catch (ModelNotFoundException) {
            Session::flash('error', __('care-plan.document_context_unavailable'));
            $this->showSignatureModal = false;
            $this->actionType = '';

            return;
        }

        $activityStatus = strtolower(is_array($activity->status)
            ? ($activity->status['coding'][0]['code'] ?? ($activity->status['text'] ?? ''))
            : (string) $activity->status);

        $blockedActivityStatuses = ['cancelled', 'completed'];

        if ($this->isTerminalCarePlan) {
            Session::flash('error', __('care-plan.cannot_mutate_terminal_care_plan', [
                'status' => CarePlanStatus::labelFor($this->carePlan->status),
            ]));

            return;
        }

        if (in_array($activityStatus, $blockedActivityStatuses)) {
            Session::flash('error', __('Виписування направлення заборонено: це призначення вже завершено або скасовано.'));

            return;
        }

        if ($activity->resolvedKind() !== 'device_request') {
            Session::flash('error', __('care-plan.referral_wrong_activity_kind'));

            return;
        }

        try {
            app(CarePlanActivityEHealthGuard::class)->assertRegisteredInEHealth($this->carePlan, $activity);
        } catch (RuntimeException $exception) {
            Session::flash('error', $exception->getMessage());

            return;
        }

        $this->redirectRoute('persons.device-requests.create', [
            'legalEntity' => legalEntity(),
            'person' => $this->carePlan->person,
            'carePlan' => $this->carePlan->id,
            'activity' => $activity->id,
        ]);
    }

    /**
     * Prepare the memo about the electronic prescription of a medical device.
     *
     * @param  string  $uuid
     * @return string  Empty when the memo is not prepared
     */
    public function loadDeviceRequestMemo(string $uuid): string
    {
        $deviceRequests = app(DeviceRequestLifecycleService::class);

        try {
            $record = app(MedicalRequestOwnership::class)->deviceForPerson($uuid, $this->carePlan->personId);
            $deviceRequests->authorizeAction(legalEntity(), 'device_request:read');

            return $deviceRequests->printoutHtml($this->carePlan->person, $record->uuid);
        } catch (Throwable $exception) {
            Log::error('CarePlanShow: failed to load referral printout: ' . $exception->getMessage());
            Session::flash('error', __('referrals.messages.memo_failed'));

            return '';
        }
    }

    public function syncReferralFromEHealth(string $requestUuid, string $kind): void
    {
        $this->authorizeCarePlanWrite();

        try {
            $ownership = app(MedicalRequestOwnership::class);
            $requestRecord = match ($kind) {
                'device_request' => $ownership->deviceForPerson($requestUuid, (int) $this->carePlan->personId),
                default => throw new ModelNotFoundException(),
            };
        } catch (ModelNotFoundException) {
            Session::flash('error', __('care-plan.document_context_unavailable'));
            $this->showSignatureModal = false;
            $this->actionType = '';

            return;
        }

        try {
            $activity = $this->ownedActivityByBasedOnUuid($requestRecord->basedOn?->value);

            $before = [
                'status' => (string) $requestRecord->status,
                'request_number' => (string) ($requestRecord->requestNumber ?? ''),
                'quantity' => (string) $requestRecord->quantity,
                'started_at' => $requestRecord->startedAt?->format('Y-m-d'),
                'ended_at' => $requestRecord->endedAt?->format('Y-m-d'),
            ];

            $dbData = $this->buildReferralSignDbData($requestRecord, $activity);
            app(ReferralRequestLifecycleService::class)->syncReferralFromRemote(
                $this->carePlan,
                $activity,
                $requestRecord,
                $kind,
                $dbData
            );

            ($requestRecord instanceof ServiceRequestRequest ? MedicalEventsRepository::serviceRequest() : MedicalEventsRepository::deviceRequest())->refreshRecord($requestRecord);

            $after = [
                'status' => (string) $requestRecord->status,
                'request_number' => (string) ($requestRecord->requestNumber ?? ''),
                'quantity' => (string) $requestRecord->quantity,
                'started_at' => $requestRecord->startedAt?->format('Y-m-d'),
                'ended_at' => $requestRecord->endedAt?->format('Y-m-d'),
            ];

            Log::info('CarePlanShow: referral synced from eHealth', [
                'request_uuid' => $requestUuid,
                'person_uuid' => $this->carePlan->person->uuid,
                'kind' => $kind,
                'before' => $before,
                'after' => $after,
            ]);

            if ($activity->status === 'scheduled') {
                Repository::carePlanActivity()->updateById($activity->id, ['status' => 'in-progress']);
            }

            $this->refreshCarePlan();

            $changes = [];
            foreach ($before as $field => $value) {
                if (($after[$field] ?? null) !== $value) {
                    $changes[] = match ($field) {
                        'status' => __('статус: ') . $this->resolveReferralStatusLabel($value) . ' → ' . $this->resolveReferralStatusLabel((string) $after[$field]),
                        'request_number' => __('номер: ') . ($value ?: '—') . ' → ' . ($after[$field] ?: '—'),
                        'quantity' => __('кількість: ') . $value . ' → ' . $after[$field],
                        'started_at' => __('початок: ') . ($value ?: '—') . ' → ' . ($after[$field] ?: '—'),
                        'ended_at' => __('кінець: ') . ($value ?: '—') . ' → ' . ($after[$field] ?: '—'),
                        default => $field,
                    };
                }
            }

            Session::flash('success', $changes === [] ? __('care-plan.referral_sync_no_changes') : __('care-plan.referral_sync_updated', ['changes' => implode('; ', $changes)]));
        } catch (ModelNotFoundException) {
            Session::flash('error', __('care-plan.document_context_unavailable'));
            $this->showSignatureModal = false;
            $this->actionType = '';

        } catch (Exception $exception) {
            Log::error('CarePlanShow: failed to sync referral from eHealth: ' . $exception->getMessage());
            Session::flash('error', __('Не вдалося оновити направлення з ЕСОЗ: ') . $exception->getMessage());
        }
    }

    /**
     * Open the page that signs the electronic prescription of a medical device.
     *
     * @param  array  $signingData
     * @return void
     */
    protected function signReferral(array $signingData): void
    {
        try {
            $requestRecord = app(MedicalRequestOwnership::class)
                ->deviceForPerson((string) $this->referralRequestIdToSign, (int) $this->carePlan->personId);
        } catch (ModelNotFoundException) {
            Session::flash('error', __('care-plan.document_context_unavailable'));
            $this->showSignatureModal = false;
            $this->actionType = '';

            return;
        }

        $this->redirectRoute('persons.device-requests.create', ['legalEntity' => legalEntity(), 'person' => $this->carePlan->person, 'draft' => $requestRecord->uuid]);
    }

    protected function resolveReferralServiceLabel(CarePlanActivity $activity): string
    {
        $display = $activity->productReferenceIdentifier?->displayValue;
        if (filled($display)) {
            return $display;
        }
        try {
            $service = $this->findServiceInCatalog(dictionary()->services()->all(), (string) $activity->productReference);
            if (filled($service['name'] ?? null)) {
                return trim(($service['code'] ?? '').' '.$service['name']);
            }
        } catch (Throwable $exception) {
            Log::warning('Care plan service label unavailable', ['exceptionType' => $exception::class]);
        }

        return __('care-plan.service_name_unavailable');
    }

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

    /**
     * @return array{
     *     employee_id: int|null,
     *     division_id: int|null,
     *     employee_uuid: string|null,
     *     legal_entity_uuid: string|null
     * }
     */
    protected function resolveReferralEmployeeContext(
        ServiceRequestRequest|DeviceRequestRequest $requestRecord,
        CarePlanActivity $activity
    ): array {
        $context = app(ReferralRequestLifecycleService::class)->resolveEmployeeContext(
            $this->carePlan,
            $activity,
            $requestRecord->employeeId
        );

        return [
            'employee_id' => $requestRecord->employeeId ?? $context['employee_id'],
            'division_id' => $requestRecord->divisionId ?? $context['division_id'],
            'employee_uuid' => $context['employee_uuid'],
            'legal_entity_uuid' => $context['legal_entity_uuid'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildReferralSignDbData(
        ServiceRequestRequest|DeviceRequestRequest $requestRecord,
        CarePlanActivity $activity
    ): array {
        $employeeContext = $this->resolveReferralEmployeeContext($requestRecord, $activity);

        return app(ReferralRequestLifecycleService::class)->buildSignDbData(
            $requestRecord,
            $activity,
            $this->carePlan,
            $employeeContext
        );
    }

}
