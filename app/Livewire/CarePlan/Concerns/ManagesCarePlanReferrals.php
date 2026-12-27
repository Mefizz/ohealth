<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Concerns;

use App\Enums\CarePlanStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Services\MedicalEvents\CarePlanActivityEHealthGuard;
use App\Services\MedicalEvents\DeviceRequestLifecycleService;
use App\Services\MedicalEvents\MedicalRequestOwnership;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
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

    /**
     * Update the electronic prescription of a medical device with its details from eHealth.
     *
     * @param  string  $requestUuid
     * @return void
     */
    public function syncDeviceRequest(string $requestUuid): void
    {
        $this->authorizeCarePlanWrite();
        $person = $this->carePlan->person;

        try {
            $deviceRequest = app(MedicalRequestOwnership::class)->deviceForPerson($requestUuid, $person->id);
            $activity = $this->ownedActivityByBasedOnUuid($deviceRequest->basedOn?->value);
        } catch (ModelNotFoundException) {
            Session::flash('error', __('care-plan.document_context_unavailable'));

            return;
        }

        $lifecycle = app(DeviceRequestLifecycleService::class);

        try {
            $details = $lifecycle->details($person, $deviceRequest->uuid);
            $synced = $lifecycle->sync($person, $details);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing a device request of a care plan');

            return;
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            return;
        }

        $activity->fresh()->markInProgress();
        $this->refreshCarePlan();

        $changes = $this->deviceRequestChanges($deviceRequest, $synced);
        Session::flash('success', $changes === []
            ? __('care-plan.referral_sync_no_changes')
            : __('care-plan.referral_sync_updated', ['changes' => implode('; ', $changes)]));
    }

    /**
     * Describe what the synchronization changed in the electronic prescription of a medical device.
     *
     * @param  DeviceRequestRequest  $before
     * @param  DeviceRequestRequest  $after
     * @return list<string>
     */
    protected function deviceRequestChanges(DeviceRequestRequest $before, DeviceRequestRequest $after): array
    {
        $values = [
            __('care-plan.referral_changes.status') => [
                $this->resolveReferralStatusLabel((string) $before->status),
                $this->resolveReferralStatusLabel((string) $after->status),
            ],
            __('care-plan.referral_changes.number') => [$before->requestNumber ?: '—', $after->requestNumber ?: '—'],
            __('care-plan.referral_changes.quantity') => [(string) $before->quantity, (string) $after->quantity],
        ];
        $changed = array_filter($values, static fn(array $value): bool => $value[0] !== $value[1]);

        return array_map(
            static fn(string $label, array $value): string => $label . ': ' . $value[0] . ' → ' . $value[1],
            array_keys($changed),
            $changed,
        );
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
}
