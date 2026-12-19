<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest;

use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\Arr;
use App\Dto\ServiceRequest\EhealthCancel as EhealthCancelData;
use App\Enums\Person\ServiceRequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\ServiceRequest\Forms\ServiceRequestCancellationForm;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\LogsExceptions;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Signed cancellation and recall of the service requests of a patient issued by the current legal entity. The page with
 * the list opens it by an event and reloads the list once a service request is changed.
 */
class ServiceRequestCancellation extends Component
{
    use LogsExceptions;

    public ServiceRequestCancellationForm $form;

    #[Locked]
    public int $personId;

    public bool $showSignatureModal = false;

    /**
     * Events of the page with the list of service requests.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'cancel-service-request' => 'openCancellation',
        'recall-service-request' => 'openRecall',
    ];

    /**
     * Set the patient whose service requests are changed.
     *
     * @param  int  $personId
     * @return void
     */
    public function mount(int $personId): void
    {
        $this->personId = $personId;
    }

    /**
     * Reasons of the selected action, descriptions keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function statusReasons(): array
    {
        return dictionary()->basics()->byName($this->form->reasonDictionary())->asCodeDescription()->all();
    }

    /**
     * Open the signing of the service request being marked as entered in error.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openCancellation(string $uuid): void
    {
        $this->openSignatureModal($uuid, ServiceRequestStatus::ENTERED_IN_ERROR);
    }

    /**
     * Open the signing of the service request being recalled as no longer needed.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openRecall(string $uuid): void
    {
        $this->openSignatureModal($uuid, ServiceRequestStatus::RECALLED);
    }

    /**
     * Sign the cancellation or the recall and send it to eHealth.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     * @throws ValidationException
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $validated = $this->form->validate();
        $record = $this->findActiveRecord($this->form->cancellingId);

        if ($record === null) {
            $this->closeUnavailable();

            return;
        }

        try {
            $snapshot = EHealth::serviceRequest()->getById($record->person->uuid, $record->uuid);

            $details = $snapshot->validate();

            if (!$this->isCancellable($details, $record)) {
                $this->closeUnavailable();

                return;
            }

            $record = Repository::serviceRequest()->importResource(
                $details,
                $record->personId,
                $record->employeeId,
                $record->divisionId,
            );
            $response = $this->submitSigned($record, $snapshot->getData(), $validated);
        } catch (SignatureException|EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while cancelling a service request');

            return;
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            return;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Error while saving the cancellation of a service request',
                __('referrals.messages.operation_failed'),
            );

            return;
        }

        $this->showSignatureModal = false;
        $this->dispatch('service-request-updated');

        if ($response === null) {
            Session::flash('info', __('care-plan.submission_pending'));
        } else {
            Session::flash('success', __(
                $this->form->isRecall() ? 'care-plan.referral_recall_success' : 'care-plan.referral_cancel_success'
            ));
        }
    }

    /**
     * Render the signature modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.service-request.service-request-cancellation');
    }

    /**
     * Select the service request and the status it gets, and open the signature modal.
     *
     * @param  string  $uuid
     * @param  ServiceRequestStatus  $status
     * @return void
     */
    protected function openSignatureModal(string $uuid, ServiceRequestStatus $status): void
    {
        if ($this->findActiveRecord($uuid) === null) {
            $this->closeUnavailable();

            return;
        }

        $this->form->reset('statusReason', 'explanatoryLetter');
        $this->resetValidation();

        $this->form->cancellingId = $uuid;
        $this->form->status = $status;
        $this->showSignatureModal = true;
    }

    /**
     * Find the active service request of the patient issued by the current legal entity.
     *
     * @param  string  $uuid
     * @return ServiceRequestRequest|null
     */
    protected function findActiveRecord(string $uuid): ?ServiceRequestRequest
    {
        return ServiceRequestRequest::forPerson($this->personId)
            ->issuedByLegalEntity(legalEntity())
            ->whereUuid($uuid)
            ->whereStatus(ServiceRequestStatus::ACTIVE->value)
            ->with('person')
            ->first();
    }

    /**
     * Whether eHealth returned the selected service request and it is still active.
     *
     * @param  ServiceRequestDetails  $details
     * @param  ServiceRequestRequest  $record
     * @return bool
     */
    protected function isCancellable(ServiceRequestDetails $details, ServiceRequestRequest $record): bool
    {
        return $details->get('id') === $record->uuid
            && data_get($details, 'subject.identifier.value') === $record->person->uuid
            && $details->get('status') === ServiceRequestStatus::ACTIVE->value;
    }

    /**
     * Sign the service request with the reason added and submit it. The rest of the signed content is the validated
     * response left unchanged, since eHealth compares it with the stored service request.
     *
     * @param  ServiceRequestRequest  $record
     * @param  array<string, mixed>  $serviceRequest  Service request as eHealth keeps it
     * @param  array<string, mixed>  $signingData  Validated values of the form
     * @return ServiceRequestDetails|array|null  Null until eHealth confirms the change
     * @throws SignatureException|EHealthException|EHealthConnectionException|ValidationException|Throwable
     */
    protected function submitSigned(
        ServiceRequestRequest $record,
        array $serviceRequest,
        array $signingData
    ): ServiceRequestDetails|array|null {
        $requestData = objectMapper()->map($this->form, EhealthCancelData::class)->toArray();
        $signedContent = signatureService()->signData(
            [...$serviceRequest, ...$requestData],
            $signingData['knedp'],
            $signingData['keyContainer'],
            $signingData['password'],
            Auth::user()->party->taxId,
        );

        $response = RemoteEHealthLinksProcessing::submitOperation(
            $record,
            ['status' => $this->form->status->value, ...Arr::toCamelCase($requestData)],
            fn (): EHealthResponse => $this->send($record, $signedContent),
            $this->form->isRecall() ? 'service_request:recall' : 'service_request:cancel',
        );

        if ($response !== null) {
            $status = ServiceRequestStatus::resolve(data_get($response, 'status')) ?? $this->form->status;
            Repository::serviceRequest()->updateClinicalStatus($record, $status->value);
        }

        return $response;
    }

    /**
     * Send the signed service request to the endpoint of the selected action.
     *
     * @param  ServiceRequestRequest  $record
     * @param  string  $signedContent
     * @return EHealthResponse
     * @throws EHealthException|EHealthConnectionException
     */
    protected function send(ServiceRequestRequest $record, string $signedContent): EHealthResponse
    {
        $payload = ['signed_data' => $signedContent, 'signed_data_encoding' => 'base64'];

        return $this->form->isRecall()
            ? EHealth::serviceRequest()->recall($record->person->uuid, $record->uuid, $payload)
            : EHealth::serviceRequest()->cancel($record->person->uuid, $record->uuid, $payload);
    }

    /**
     * Close the signature modal of a service request that can't be changed.
     *
     * @return void
     */
    protected function closeUnavailable(): void
    {
        $this->showSignatureModal = false;
        Session::flash('error', __('referrals.messages.action_unavailable'));
    }
}
