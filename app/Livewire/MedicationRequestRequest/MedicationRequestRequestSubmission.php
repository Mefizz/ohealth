<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequestRequest;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\MedicationRequestRequest\DraftForm as DraftFormData;
use App\Dto\MedicationRequestRequest\Ehealth as EhealthData;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Enums\Person\AuthenticationMethod;
use App\Enums\Person\MedicationRequestStatus;
use App\Enums\ProgramQualificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Livewire\MedicationRequestRequest\Forms\MedicationRequestDraftForm;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Repositories\MedicalEvents\MedicalEventsRequestStatuses;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\LogsExceptions;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Creates the stored drafts of prescriptions in eHealth, signs them and stores the prescriptions eHealth returns.
 * The pages with the drafts open it by events and reload the drafts once a request is changed.
 */
class MedicationRequestRequestSubmission extends Component
{
    use LogsExceptions;

    public MedicationRequestDraftForm $form;

    /**
     * Local ID of the patient.
     *
     * @var int
     */
    #[Locked]
    public int $personId;

    /**
     * Authentication methods of the patient.
     *
     * @var list<array{uuid: string, label: string, type: string, phone: string}>
     */
    #[Locked]
    public array $authMethods = [];

    public bool $showSignatureModal = false;

    /**
     * Events of the pages with the prescriptions.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'sign-medication-request-request' => 'openSigning',
        'prequalify-medication-request-request' => 'prequalify',
        'reopen-medication-request-request' => 'reopen',
        'withdraw-medication-request-request' => 'withdraw',
    ];

    /**
     * Set the patient whose prescriptions are signed.
     *
     * @param  int  $personId
     * @param  array  $authMethods
     * @return void
     */
    public function mount(int $personId, array $authMethods = []): void
    {
        $this->personId = $personId;
        $this->authMethods = $authMethods;
    }

    /**
     * Open the signature modal, creating the request in eHealth first when it is still a draft.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openSigning(string $uuid): void
    {
        $this->showSignatureModal = false;
        $request = $this->findRequest($uuid);

        if ($request?->isDraft()) {
            $request = $this->isReadyForCreation($request) ? $this->createInEHealth($request) : null;
        } elseif (!$request?->isAwaitingSignature()) {
            Session::flash('error', __('medication-requests.draft_not_editable'));

            return;
        }

        if ($request !== null) {
            $this->fillForm($request);
            $this->resetValidation();
            $this->showSignatureModal = true;
        }
    }

    /**
     * Check the draft with eHealth and tell the user that it can be issued.
     *
     * @param  string  $uuid
     * @return void
     */
    public function prequalify(string $uuid): void
    {
        $request = $this->findRequest($uuid);

        if (!$request?->isDraft()) {
            Session::flash('error', __('medication-requests.draft_not_editable'));
        } elseif ($this->isReadyForCreation($request)) {
            Session::flash('success', __('medication-requests.prequalify_passed'));
        }
    }

    /**
     * Sign the request as eHealth keeps it and store the prescription eHealth creates from it.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     * @throws ValidationException
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $signingData = $this->form->validate($this->form->signingRules());
        $request = $this->findRequest($this->form->uuid);

        if (!$request?->isAwaitingSignature()) {
            $this->showSignatureModal = false;
            Session::flash('error', __('medication-requests.draft_not_editable'));

            return;
        }

        $content = $this->contentToSign($request);

        if ($content === null) {
            $this->showSignatureModal = false;

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                $content,
                $signingData['knedp'],
                $signingData['keyContainer'],
                $signingData['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing medication request request');

            return;
        }

        $this->showSignatureModal = false;
        $this->submit($request, $signedContent);
    }

    /**
     * Reject the request in eHealth and turn it back into a draft, so that the user can change it.
     *
     * @param  string  $uuid
     * @return void
     */
    public function reopen(string $uuid): void
    {
        $request = $this->rejectInEHealth($uuid);

        if ($request !== null) {
            Repository::medicationRequest()->reopen($request);
            Session::flash('success', __('medication-requests.reopened'));
        }

        $this->dispatch('medication-request-updated');
    }

    /**
     * Reject the request in eHealth before it is signed.
     *
     * @param  string  $uuid
     * @return void
     */
    public function withdraw(string $uuid): void
    {
        $request = $this->rejectInEHealth($uuid);

        if ($request !== null) {
            Repository::medicationRequest()->saveStatus($request, MedicationRequestStatus::REJECTED->value);
            Session::flash('success', __('medication-requests.withdrawn'));
        }

        $this->dispatch('medication-request-updated');
    }

    /**
     * Render the signature modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.medication-request-request.medication-request-request-submission');
    }

    /**
     * Request of the patient issued by the current legal entity, null when there is no such request.
     *
     * @param  string  $uuid
     * @return MedicationRequestRequest|null
     */
    protected function findRequest(string $uuid): ?MedicationRequestRequest
    {
        return MedicationRequestRequest::forPerson($this->personId)
            ->onlyRequests()
            ->issuedByLegalEntity(legalEntity())
            ->whereUuid($uuid)
            ->with('person')
            ->first();
    }

    /**
     * Fill the form with the stored request, keeping the selected signature provider.
     *
     * @param  MedicationRequestRequest  $request
     * @return void
     */
    protected function fillForm(MedicationRequestRequest $request): void
    {
        $this->form->fill(objectMapper()->map($request, DraftFormData::class));
    }

    /**
     * Whether the draft is complete and eHealth allows to issue it, flashing the reason when it is not.
     *
     * @param  MedicationRequestRequest  $request
     * @return bool
     */
    protected function isReadyForCreation(MedicationRequestRequest $request): bool
    {
        $this->fillForm($request);

        return $this->isSubmittable($request) && $this->isQualified();
    }

    /**
     * Validate the stored draft, flashing the first error; the user corrects it on the page of the draft.
     * A draft based on an activity has to match it and to fit into the quantity left.
     *
     * @param  MedicationRequestRequest  $request
     * @return bool
     */
    protected function isSubmittable(MedicationRequestRequest $request): bool
    {
        $rules = $this->form->rulesForSubmission();

        if ($this->form->basedOn !== []) {
            $activity = $request->carePlanActivity(legalEntity()->id);

            if (!$activity?->isOpenForRequests()) {
                Session::flash('error', __('referrals.activity_required'));

                return false;
            }

            $rules = [...$rules, ...$this->form->rulesForActivity($activity)];

            if ($activity->plannedQuantity() !== null) {
                $rules['quantity'][] = 'lte:' . $this->remainingQuantity($activity, $request);
            }
        }

        try {
            $this->form->validateWithCourse($rules);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            return false;
        }

        return true;
    }

    /**
     * Quantity of the activity not taken by its other prescriptions, drafts included.
     *
     * @param  CarePlanActivity  $activity
     * @param  MedicationRequestRequest  $request
     * @return float
     */
    protected function remainingQuantity(CarePlanActivity $activity, MedicationRequestRequest $request): float
    {
        return max(0.0, $activity->plannedQuantity() - Repository::medicationRequest()->issuedCarePlanQuantity(
            $activity->uuid,
            MedicalEventsRequestStatuses::EXCLUDED_FROM_RESERVED_SUM,
            $request->uuid,
        ));
    }

    /**
     * Check with eHealth that the prescription can be issued under its medical program.
     *
     * @return bool
     */
    protected function isQualified(): bool
    {
        $payload = objectMapper()->map($this->form, EhealthData::class)->toArray();

        try {
            $programs = EHealth::medicationRequestRequest()->prequalify([
                'medication_request_request' => Arr::except($payload, 'medical_program_id'),
                'programs' => [['id' => $payload['medical_program_id']]],
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while prequalifying a medication request request');

            return false;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Prequalification of a medication request request is not valid');

            return false;
        }

        $rejectedProgram = $programs->first(
            static fn(ProgramQualificationDetails $details): bool
                => $details->get('status') === ProgramQualificationStatus::INVALID->value,
        );

        if ($rejectedProgram !== null) {
            Session::flash('error', $rejectedProgram->get('rejection_reason') ?? __('medication-requests.prequalify_failed'));
        }

        return $rejectedProgram === null;
    }

    /**
     * Create the request in eHealth and store it with the number eHealth gives, null when it is not created.
     *
     * @param  MedicationRequestRequest  $request
     * @return MedicationRequestRequest|null
     */
    protected function createInEHealth(MedicationRequestRequest $request): ?MedicationRequestRequest
    {
        try {
            $details = EHealth::medicationRequestRequest()->create([
                'medication_request_request' => objectMapper()->map($this->form, EhealthData::class)->toArray(),
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while creating a medication request request');

            return null;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Created medication request request is not valid');

            return null;
        }

        try {
            Repository::medicationRequest()->save($this->mapped($details, $request), $request);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Created medication request request is not stored',
                __('medication-requests.created_not_stored', ['number' => $details->get('request_number')]),
            );

            return null;
        }

        $this->dispatch('medication-request-updated');

        return $request;
    }

    /**
     * Request as eHealth keeps it now, null when it cannot be signed. eHealth accepts only its own content signed,
     * so the response is validated and then signed without changes.
     *
     * @param  MedicationRequestRequest  $request
     * @return array|null
     */
    protected function contentToSign(MedicationRequestRequest $request): ?array
    {
        try {
            $response = EHealth::medicationRequestRequest()->getById($request->person->uuid, $request->uuid);
            $details = $response->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting a medication request request to sign');

            return null;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse(
                $exception,
                'Medication request request to sign is not valid',
                __('medication-requests.signing_details_incomplete'),
            );

            return null;
        }

        $error = match (true) {
            $details->get('id') !== $request->uuid => 'signing_details_wrong_request',
            data_get($details, 'person.id') !== $request->person->uuid => 'signing_details_wrong_patient',
            MedicationRequestStatus::resolve($details->get('status')) !== MedicationRequestStatus::NEW => 'signing_details_not_new',
            default => null,
        };

        if ($error !== null) {
            Session::flash('error', __('medication-requests.' . $error));
        }

        return $error === null ? $response->getData() : null;
    }

    /**
     * Submit the signed request, store the prescription eHealth creates and tell the user how the patient gets its code.
     *
     * @param  MedicationRequestRequest  $request
     * @param  string  $signedContent
     * @return void
     */
    protected function submit(MedicationRequestRequest $request, string $signedContent): void
    {
        $activity = $request->carePlanActivity(legalEntity()->id);
        $remainingQuantity = $activity?->plannedQuantity() === null ? null : $this->remainingQuantity($activity, $request);

        try {
            $details = EHealth::medicationRequestRequest()->sign($request->uuid, [
                'signed_medication_request_request' => $signedContent,
                'signed_content_encoding' => 'base64',
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while signing a medication request request');

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse(
                $exception,
                'Signed prescription is not valid',
                __('medication-requests.signed_not_confirmed', ['number' => $request->requestNumber]),
            );

            return;
        }

        $this->storePrescription($request, $details);
        $activity?->markInProgress();
        $this->flashSigned($details);

        if ($remainingQuantity !== null) {
            $this->warnAboutRemainingQuantity($remainingQuantity);
        }

        $this->dispatch('medication-request-updated');
    }

    /**
     * Store the prescription eHealth has created. The signing is recorded first, so that it is not repeated when
     * the prescription is not stored.
     *
     * @param  MedicationRequestRequest  $request
     * @param  MedicationRequestDetails  $details
     * @return void
     */
    protected function storePrescription(MedicationRequestRequest $request, MedicationRequestDetails $details): void
    {
        try {
            Repository::medicationRequest()->recordSigned($request, $details->toArray());
            Repository::medicationRequest()->savePrescription($this->mapped($details, $request), $request);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Signed prescription is not stored', __('medication-requests.signed_details_pending'));
        }
    }

    /**
     * Tell the user the number of the prescription and whether the patient gets its code in a message or in the memo.
     *
     * @param  MedicationRequestDetails  $details
     * @return void
     */
    protected function flashSigned(MedicationRequestDetails $details): void
    {
        $authMethod = array_find(
            $this->authMethods,
            fn(array $method): bool => $method['uuid'] === $this->form->informWith,
        );
        $isInformed = !$this->form->isNotificationDisabled() && in_array(
            $authMethod['type'] ?? null,
            [AuthenticationMethod::OTP->value, AuthenticationMethod::THIRD_PERSON->value],
            true,
        );

        Session::flash('success', $isInformed
            ? __('care-plan.eprescription_signed_sms', [
                'number' => $details->get('request_number'),
                'phone' => $authMethod['phone'] !== '' ? $authMethod['phone'] : __('medication-requests.patient_phone'),
            ])
            : __('care-plan.eprescription_signed_print', ['number' => $details->get('request_number')]));
    }

    /**
     * Warn the user when the quantity left in the care plan is not enough for one more such prescription.
     *
     * @param  float  $remainingQuantity  Quantity left before the prescription
     * @return void
     */
    protected function warnAboutRemainingQuantity(float $remainingQuantity): void
    {
        $quantity = (float) $this->form->quantity;

        if ($remainingQuantity - $quantity < $quantity) {
            Session::flash('warning', __('care-plan.eprescription_remaining_qty_warning', [
                'remaining' => $remainingQuantity,
                'unit' => $this->form->quantityCode,
            ]));
        }
    }

    /**
     * Reject the request that waits for the signature in eHealth, null when it is not rejected.
     *
     * @param  string  $uuid
     * @return MedicationRequestRequest|null
     */
    protected function rejectInEHealth(string $uuid): ?MedicationRequestRequest
    {
        $request = $this->findRequest($uuid);

        if (!$request?->isAwaitingSignature()) {
            Session::flash('error', __('medication-requests.draft_not_editable'));

            return null;
        }

        try {
            $details = EHealth::medicationRequestRequest()->reject($request->uuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while rejecting a medication request request');

            return null;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Rejected medication request request is not valid');

            return null;
        }

        if (MedicationRequestStatus::resolve($details->get('status')) !== MedicationRequestStatus::REJECTED) {
            Session::flash('error', __('medication-requests.not_rejected'));

            return null;
        }

        return $request;
    }

    /**
     * Validated response mapped to model attributes.
     *
     * @param  MedicationRequestDetails  $details
     * @param  MedicationRequestRequest  $request
     * @return MedicationRequestData
     */
    protected function mapped(MedicationRequestDetails $details, MedicationRequestRequest $request): MedicationRequestData
    {
        return objectMapper()->map($details, MedicationRequestData::class)->withPatient($request->person->uuid);
    }

    /**
     * Log the errors of a response that does not match the contract of eHealth and tell the user about it.
     *
     * @param  ValidationException  $exception
     * @param  string  $logMessage
     * @param  string|null  $flashMessage  Message shown instead of the default one
     * @return void
     */
    protected function handleInvalidResponse(ValidationException $exception, string $logMessage, ?string $flashMessage = null): void
    {
        Log::channel('e_health_errors')->error($logMessage, ['errors' => $exception->errors()]);
        Session::flash('error', $flashMessage ?? __('referrals.messages.operation_failed'));
    }
}
