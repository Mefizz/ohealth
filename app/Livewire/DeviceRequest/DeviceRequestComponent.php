<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequest;

use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Person\DeviceRequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\LogsExceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Work with the device requests of a patient as eHealth keeps them. The pages with the device requests call the actions
 * by events and reload the device requests once one of them is changed.
 */
abstract class DeviceRequestComponent extends Component
{
    use LogsExceptions;

    /**
     * Local ID of the patient.
     *
     * @var int
     */
    #[Locked]
    public int $personId;

    /**
     * Patient the device requests are issued for.
     *
     * @return Person
     */
    #[Computed]
    public function person(): Person
    {
        return Person::findOrFail($this->personId);
    }

    /**
     * Device request of the patient as eHealth keeps it, flashing the reason when it is not returned.
     *
     * @param  string  $uuid
     * @return DeviceRequestDetails|null
     */
    protected function findDetails(string $uuid): ?DeviceRequestDetails
    {
        try {
            $details = EHealth::deviceRequest()->getById($this->person->uuid, $uuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting a device request');

            return null;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Device request is not valid');

            return null;
        }

        if (!$this->isRequested($details, $uuid)) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return null;
        }

        return $details;
    }

    /**
     * Whether eHealth returned the requested device request of the patient.
     *
     * @param  DeviceRequestDetails  $details
     * @param  string  $uuid
     * @return bool
     */
    protected function isRequested(DeviceRequestDetails $details, string $uuid): bool
    {
        return $details->get('id') === $uuid
            && data_get($details, 'subject.identifier.value') === $this->person->uuid;
    }

    /**
     * Whether the device request is active and issued by the current legal entity.
     *
     * @param  DeviceRequestDetails  $details
     * @return bool
     */
    protected function isActiveOwn(DeviceRequestDetails $details): bool
    {
        return $this->isIssuedByLegalEntity($details)
            && DeviceRequestStatus::resolve($details->get('status')) === DeviceRequestStatus::ACTIVE;
    }

    /**
     * Whether the device request is issued by the current legal entity.
     *
     * @param  DeviceRequestDetails  $details
     * @return bool
     */
    protected function isIssuedByLegalEntity(DeviceRequestDetails $details): bool
    {
        return data_get($details, 'requester_legal_entity.identifier.value') === legalEntity()->uuid;
    }

    /**
     * Store the device request as eHealth keeps it and submit its new status. eHealth processes the change with a job,
     * which is followed until it is finished.
     *
     * @param  DeviceRequestDetails  $details
     * @param  DeviceRequestStatus  $status
     * @param  callable(): EHealthResponse  $send
     * @param  string  $requiredScope
     * @return bool
     */
    protected function submitStatus(
        DeviceRequestDetails $details,
        DeviceRequestStatus $status,
        callable $send,
        string $requiredScope,
    ): bool {
        try {
            $record = Repository::deviceRequest()->sync($details, $this->person);
            $result = RemoteEHealthLinksProcessing::submitOperation($record, ['status' => $status->value], $send, $requiredScope);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while changing the status of a device request');

            return false;
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            return false;
        } catch (InvalidArgumentException $exception) {
            Session::flash('error', $exception->getMessage());

            return false;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Submitted change of a device request is not stored',
                __('referrals.messages.operation_failed'),
            );

            return false;
        }

        Session::flash(
            $result === null ? 'info' : 'success',
            __($result === null ? 'device-requests.messages.change_pending' : 'device-requests.messages.status_changed'),
        );

        return true;
    }

    /**
     * Local record of the device request, null when it has not been stored.
     *
     * @param  string  $uuid
     * @return DeviceRequestRequest|null
     */
    protected function findRecord(string $uuid): ?DeviceRequestRequest
    {
        return DeviceRequestRequest::forPerson($this->personId)->whereUuid($uuid)->first();
    }

    /**
     * Device request with the dictionary descriptions of the device type, which eHealth returns as a code.
     *
     * @param  DeviceRequestDetails  $details
     * @return array<string, mixed>
     */
    protected function described(DeviceRequestDetails $details): array
    {
        $deviceRequest = $details->except('urgent')->all();

        foreach ($deviceRequest['code']['coding'] ?? [] as $index => $coding) {
            $deviceRequest['code']['coding'][$index]['display'] = dictionary()->basics()
                ->byName($coding['system'], false)
                ->flattenedChildValues()
                ->get($coding['code'], $coding['code']);
        }

        return $deviceRequest;
    }

    /**
     * Log the errors of a response that does not match the contract of eHealth and tell the user about it.
     *
     * @param  ValidationException  $exception
     * @param  string  $logMessage
     * @return void
     */
    protected function handleInvalidResponse(ValidationException $exception, string $logMessage): void
    {
        Log::channel('e_health_errors')->error($logMessage, ['errors' => $exception->errors()]);
        Session::flash('error', __('device-requests.messages.invalid_response'));
    }
}
