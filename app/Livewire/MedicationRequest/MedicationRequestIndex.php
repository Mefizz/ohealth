<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequest;

use App\Classes\eHealth\Api\Responses\Collections\MedicationDispenseDetails;
use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationDetails;
use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Dto\MedicationDispense\Ehealth as EhealthData;
use App\Dto\MedicationDispense\EhealthPayment as EhealthPaymentData;
use App\Dto\MedicationDispense\EhealthQualify as EhealthQualifyData;
use App\Enums\Medication\MedicationDispenseStatus;
use App\Enums\Person\MedicationRequestStatus;
use App\Enums\ProgramQualificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Livewire\MedicationRequest\Forms\MedicationDispenseForm;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Search of medication requests by number and dispensing of their medications in a pharmacy.
 */
class MedicationRequestIndex extends Component
{
    public MedicationDispenseForm $form;

    public string $requestNumber = '';

    /**
     * Medication requests found in eHealth.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $searchResults = [];

    public bool $hasSearched = false;

    public bool $showSignatureModal = false;

    /**
     * Find the medication requests with the entered number in eHealth.
     *
     * @return void
     */
    public function search(): void
    {
        $this->reset('searchResults', 'hasSearched');
        $this->form->reset();

        $characters = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $this->requestNumber));
        $this->requestNumber = implode('-', str_split($characters, 4));

        $this->validate(
            ['requestNumber' => ['required', 'string', 'max:19']],
            attributes: ['requestNumber' => __('medication-requests.pharmacy.request_number')],
        );

        $this->loadMedicationRequests();
    }

    /**
     * Choose the medication request to dispense and get the medications its medical program allows.
     *
     * @param  string  $medicationRequestId
     * @return void
     */
    public function selectRequest(string $medicationRequestId): void
    {
        $this->form->reset();

        $medicationRequest = $this->findMedicationRequest($medicationRequestId);

        if (
            $medicationRequest === null
            || MedicationRequestStatus::resolve($medicationRequest['status']) !== MedicationRequestStatus::ACTIVE
        ) {
            Session::flash('error', __('medication-requests.pharmacy.messages.unavailable'));

            return;
        }

        $divisionUuid = Auth::user()->getPharmacistEmployee()?->division?->uuid;

        if ($divisionUuid === null) {
            Session::flash('error', __('medication-requests.pharmacy.messages.pharmacist_missing'));

            return;
        }

        $this->form->medicalProgramId = $medicationRequest['medical_program']['id'];
        $this->form->divisionId = $divisionUuid;

        $participants = $this->fetchParticipants($medicationRequestId);

        if ($participants === []) {
            $this->form->reset();

            return;
        }

        $medicationInfo = $medicationRequest['medication_info'];

        $this->form->medicationRequestId = $medicationRequestId;
        $this->form->fundingSource = $medicationRequest['medical_program']['funding_source'];
        $this->form->participants = $participants;
        $this->form->participantId = count($participants) === 1 ? $participants[0]['id'] : '';
        $this->form->medicationQty = (string) (
            $medicationInfo['medication_remaining_qty'] ?? $medicationInfo['medication_qty']
        );
    }

    /**
     * Validate the dispense and open the signature modal.
     *
     * @return void
     */
    public function openDispenseSignature(): void
    {
        $this->showSignatureModal = $this->validateForm($this->form->rulesForDispense()) !== null;
    }

    /**
     * Dispense the medication: create the medication dispense in eHealth, sign and process it.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $validated = $this->validateForm([...$this->form->rulesForDispense(), ...$this->form->signingRules()]);

        if ($validated === null) {
            $this->showSignatureModal = $this->getErrorBag()->hasAny(['form.knedp', 'form.keyContainer', 'form.password']);

            return;
        }

        $this->showSignatureModal = false;

        try {
            $medicationDispense = $this->dispense($validated);
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing medication dispense');

            return;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when dispensing medication');

            return;
        } catch (Throwable $exception) {
            $this->handleOperationErrors(
                $exception,
                'Medication is not dispensed',
                __('medication-requests.pharmacy.messages.dispense_failed'),
            );

            return;
        }

        $this->form->reset();

        if ($medicationDispense['status'] === MedicationDispenseStatus::PROCESSED->value) {
            Session::flash('success', __('medication-requests.pharmacy.messages.dispensed'));
        } else {
            Session::flash('warning', __('medication-requests.pharmacy.messages.not_processed'));
        }

        $this->loadMedicationRequests();
    }

    /**
     * Render the search page of medication requests.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.medication-request.medication-request-index');
    }

    /**
     * Get the medication requests with the entered number from eHealth.
     *
     * @return void
     */
    protected function loadMedicationRequests(): void
    {
        try {
            $medicationRequests = EHealth::medicationRequest()
                ->searchByPharmacy(['request_number' => $this->requestNumber])
                ->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while searching for medication requests');

            return;
        } catch (Throwable $exception) {
            $this->handleOperationErrors(
                $exception,
                'Medication requests are not found',
                __('medication-requests.search_failed'),
            );

            return;
        }

        $this->searchResults = collect($medicationRequests)
            ->map(static fn (MedicationRequestDetails $medicationRequest): array => Arr::only(
                $medicationRequest->all(),
                ['id', 'status', 'request_number', 'medical_program', 'medication_info'],
            ))
            ->values()
            ->all();
        $this->hasSearched = true;
    }

    /**
     * Find the medication request among the search results.
     *
     * @param  string  $medicationRequestId
     * @return array<string, mixed>|null
     */
    protected function findMedicationRequest(string $medicationRequestId): ?array
    {
        return array_find(
            $this->searchResults,
            static fn (array $medicationRequest): bool => $medicationRequest['id'] === $medicationRequestId,
        );
    }

    /**
     * Get the medications the medical program allows for the medication request, flashing the reason when there are none.
     *
     * @param  string  $medicationRequestId
     * @return list<array<string, mixed>>
     */
    protected function fetchParticipants(string $medicationRequestId): array
    {
        try {
            /** @var ProgramQualificationDetails|null $program */
            $program = EHealth::medicationRequest()
                ->qualify($medicationRequestId, objectMapper()->map($this->form, EhealthQualifyData::class)->toArray())
                ->validate()
                ->firstWhere('program_id', $this->form->medicalProgramId);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when checking the medical program of a medication request');

            return [];
        } catch (Throwable $exception) {
            $this->handleOperationErrors(
                $exception,
                'Medical program of a medication request is not checked',
                __('medication-requests.pharmacy.messages.program_unavailable'),
            );

            return [];
        }

        $participants = $program?->get('status') === ProgramQualificationStatus::VALID->value
            ? $program->get('participants')
            : [];

        if ($participants === []) {
            Session::flash(
                'error',
                $program?->get('rejection_reason') ?? __('medication-requests.pharmacy.messages.program_unavailable'),
            );
        }

        return $participants;
    }

    /**
     * Create the medication dispense and process its signed content. eHealth processes the dispense at once when the
     * medical program does not require a signature.
     *
     * @param  array<string, mixed>  $validated  Form data
     * @return MedicationDispenseDetails
     * @throws EHealthConnectionException|EHealthException|SignatureException|ValidationException
     */
    protected function dispense(array $validated): MedicationDispenseDetails
    {
        $response = EHealth::medicationDispense()->create(
            ['medication_dispense' => objectMapper()->map($this->form, EhealthData::class)->toArray()],
            $validated['code'],
        );
        $medicationDispense = $response->validate();

        if ($medicationDispense['status'] !== MedicationDispenseStatus::NEW->value) {
            return $medicationDispense;
        }

        $signedContent = signatureService()->signData(
            [...$response->getData(), ...objectMapper()->map($this->form, EhealthPaymentData::class)->toArray()],
            $validated['knedp'],
            $validated['keyContainer'],
            $validated['password'],
            Auth::user()->party->taxId,
        );

        return EHealth::medicationDispense()
            ->process($medicationDispense['id'], [
                'signed_medication_dispense' => $signedContent,
                'signed_content_encoding' => 'base64',
            ])
            ->validate();
    }

    /**
     * Validate the form against the given rules, flashing the first error.
     *
     * @param  array  $rules
     * @return array|null  Null when the data is invalid
     */
    protected function validateForm(array $rules): ?array
    {
        try {
            return $this->form->validate($rules);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return null;
        }
    }

    /**
     * Log an unexpected failure and flash the given message.
     *
     * @param  Throwable  $exception
     * @param  string  $logMessage
     * @param  string  $flashMessage
     * @return void
     */
    protected function handleOperationErrors(Throwable $exception, string $logMessage, string $flashMessage): void
    {
        Log::channel('e_health_errors')->error($logMessage, [
            'class' => static::class,
            'exception' => $exception::class,
            'error_message' => $exception->getMessage(),
        ]);

        Session::flash('error', $flashMessage);
    }
}
