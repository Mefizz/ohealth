<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequest;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\MedicationRequestRequest\EhealthReject as EhealthRejectData;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Enums\Person\MedicationRequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Livewire\MedicationRequest\Forms\MedicationRequestRejectionForm;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Throwable;

/**
 * Signed rejection of an active prescription issued by mistake or lost by the patient.
 */
class MedicationRequestRejection extends MedicationRequestComponent
{
    public MedicationRequestRejectionForm $form;

    public bool $showSignatureModal = false;

    /**
     * Reasons of the rejection, descriptions keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function reasons(): array
    {
        return dictionary()->basics()->byName(MedicationRequestRejectionForm::REASON_DICTIONARY)->asCodeDescription()->all();
    }

    /**
     * Open the signing of the rejection.
     *
     * @param  string  $uuid
     * @return void
     */
    #[On('reject-medication-request')]
    public function open(string $uuid): void
    {
        $this->showSignatureModal = false;

        if ($this->findRejectable($uuid) === null) {
            return;
        }

        $this->form->reset('rejectReasonCode', 'rejectReason');
        $this->form->uuid = $uuid;
        $this->resetValidation();
        $this->showSignatureModal = true;
    }

    /**
     * Sign the prescription as eHealth keeps it with the reason added, reject it and store the result.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     * @throws ValidationException
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $signingData = $this->form->validate();
        $record = $this->findRejectable($this->form->uuid);

        if ($record === null) {
            $this->showSignatureModal = false;

            return;
        }

        try {
            $response = EHealth::medicationRequest()->getById($record->person->uuid, $record->prescriptionUuid());

            if (!$this->isActive($response->validate(), $record)) {
                $this->showSignatureModal = false;
                Session::flash('error', __('medication-requests.not_active'));

                return;
            }

            $signedContent = signatureService()->signData(
                [...$response->getData(), ...objectMapper()->map($this->form, EhealthRejectData::class)->toArray()],
                $signingData['knedp'],
                $signingData['keyContainer'],
                $signingData['password'],
                Auth::user()->party->taxId,
            );
            $details = EHealth::medicationRequest()->reject($record->prescriptionUuid(), [
                'signed_medication_reject' => $signedContent,
                'signed_content_encoding' => 'base64',
            ])->validate();
        } catch (SignatureException|EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while rejecting a prescription');

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Rejected prescription is not valid');

            return;
        }

        $this->showSignatureModal = false;
        $this->storeRejected($record, $details);
        $this->dispatch('medication-request-updated');
    }

    /**
     * Render the signature modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.medication-request.medication-request-rejection');
    }

    /**
     * Issued prescription the user can reject, flashing the reason when it cannot be rejected.
     *
     * @param  string  $uuid
     * @return MedicationRequestRequest|null
     */
    protected function findRejectable(string $uuid): ?MedicationRequestRequest
    {
        $record = $this->findIssued($uuid);

        if ($record !== null && !MedicationRequestRequest::whereKey($record->id)->manageableBy(Auth::user(), legalEntity())->exists()) {
            Session::flash('error', __('medication-requests.not_manageable'));

            return null;
        }

        return $record;
    }

    /**
     * Whether eHealth returned the chosen prescription of the patient and it is still active.
     *
     * @param  MedicationRequestDetails  $details
     * @param  MedicationRequestRequest  $record
     * @return bool
     */
    protected function isActive(MedicationRequestDetails $details, MedicationRequestRequest $record): bool
    {
        return $details->get('id') === $record->prescriptionUuid()
            && data_get($details, 'person.id') === $record->person->uuid
            && MedicationRequestStatus::resolve($details->get('status')) === MedicationRequestStatus::ACTIVE;
    }

    /**
     * Store the rejected prescription. The response to the rejection may still have the previous status.
     *
     * @param  MedicationRequestRequest  $record
     * @param  MedicationRequestDetails  $details
     * @return void
     */
    protected function storeRejected(MedicationRequestRequest $record, MedicationRequestDetails $details): void
    {
        $data = objectMapper()->map($details, MedicationRequestData::class);
        $data->status = MedicationRequestStatus::REJECTED->value;
        $data->rejectReasonCode ??= $this->form->rejectReasonCode;

        try {
            Repository::medicationRequest()->syncMany([$data], $record->person, MedicationRequestRequest::TYPE_PRESCRIPTION);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Rejected prescription is not stored', __('medication-requests.rejected_not_stored'));

            return;
        }

        Session::flash('success', __('medication-requests.rejected'));
    }
}
