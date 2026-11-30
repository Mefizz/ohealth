<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Classes\eHealth\Api\Approval;
use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Dto\CarePlan\Ehealth as CarePlanEhealth;
use App\Dto\CarePlan\Model as CarePlanData;
use App\Enums\CarePlanStatus;
use App\Enums\CarePlanTermsOfService;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Exceptions\MedicalEvents\ClinicalStorageException;
use App\Exceptions\Signature\SignatureException;
use App\Livewire\CarePlan\Concerns\HandlesCarePlanApprovalSms;
use App\Livewire\CarePlan\Forms\CarePlanForm;
use App\Livewire\CarePlan\Forms\PatientSearchForm;
use App\Livewire\Concerns\SubmitsClinicalOperations;
use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\CarePlan;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use App\Services\MedicalEvents\CarePlanApprovalService;
use App\Services\MedicalEvents\MedicalRequestOwnership;
use App\Traits\InteractsWithApprovals;
use App\Traits\SynchronizesCarePlans;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Shared flow of the care plan create and edit pages: the form, its dictionaries and encounter data,
 * and signing and sending the care plan to eHealth.
 */
abstract class BaseCarePlanComponent extends BasePatientComponent
{
    use SynchronizesCarePlans;
    use SubmitsClinicalOperations;
    use InteractsWithApprovals;
    use HandlesCarePlanApprovalSms;

    /**
     * Whether the KEP signature modal is open.
     *
     * @var bool
     */
    public bool $showSignatureModal = false;

    /**
     * Whether the modal for choosing the patient's authentication method of the approval is open.
     *
     * @var bool
     */
    public bool $showMethodSelectionModal = false;

    /**
     * eHealth UUID of the patient the care plan is created for.
     *
     * @var string
     */
    public string $patientUuid = '';

    /**
     * eHealth UUID of the condition passed in the query string, used to narrow the care plan addresses.
     *
     * @var string
     */
    public string $conditionUuid = '';

    /**
     * Kind of the medical record selected in the supporting info picker.
     *
     * @var string
     */
    public string $medicalRecordType = 'CONDITION';

    /**
     * UUID of the care plan document, known once the care plan has been stored locally.
     *
     * @var string|null
     */
    public ?string $carePlanUuid = null;

    /**
     * Fields of the care plan being created or edited.
     *
     * @var CarePlanForm
     */
    public CarePlanForm $form;

    /**
     * Criteria of the local patient search, used when the patient is not fixed by the route.
     *
     * @var PatientSearchForm
     */
    public PatientSearchForm $patientSearch;

    /**
     * Entries of the eHealth/care_plan_categories dictionary.
     *
     * @var array
     */
    public array $categories = [];

    /**
     * Category codes allowed for the selected encounter.
     *
     * @var list<string>
     */
    #[Locked]
    public array $allowedCategoryCodes = [];

    /**
     * Diagnoses of the selected encounter, shown read-only on the form.
     *
     * @var array<int, array{date: string, name: string}>
     */
    public array $diagnoses = [];

    /**
     * Authentication methods of the patient, loaded from eHealth only.
     *
     * @var array
     */
    #[Locked]
    public array $authMethods = [];

    /**
     * Patients found by the local patient search.
     *
     * @var array
     */
    public array $patientSearchResults = [];

    /**
     * Whether the user may pick another patient, i.e. neither the patient nor the encounter comes from the route.
     *
     * @var bool
     */
    public bool $allowsPatientChange = false;

    /**
     * Dictionaries loaded by FormTrait::getDictionary(), keyed by dictionary name.
     *
     * @var array<string, array>|null
     */
    public ?array $dictionaries = [];

    /**
     * Active doctors and specialists of the legal entity who may be co-authors.
     *
     * @var array
     */
    public array $doctors = [];

    /**
     * Dictionaries to load via FormTrait::getDictionary().
     *
     * @var list<string>
     */
    protected array $dictionaryNames = [
        'eHealth/care_plan_categories',
        'eHealth/encounter_classes',
        'PROVIDING_CONDITION',
    ];

    /**
     * Available encounters that have been confirmed by eHealth (for the encounter selector).
     *
     * @var array
     */
    public array $availableEncounters = [];

    /**
     * Active episodes of the patient which may be attached as supporting info.
     *
     * @var array
     */
    public array $availableEpisodes = [];

    /**
     * Error to flash when the user may not save or send the care plan, null when the action is allowed.
     *
     * @return string|null
     */
    abstract protected function permissionError(): ?string;

    /**
     * Keep the validated form in the database as a local care plan.
     *
     * @param  array{personId: int, authorId: int, encounterId: int}  $ids  Local IDs resolved while preparing the form
     * @param  bool  $forSubmission  Whether the care plan is stored to be sent to eHealth right away
     * @return CarePlan
     * @throws ClinicalStorageException
     */
    abstract protected function storeLocally(array $ids, bool $forSubmission = false): CarePlan;

    /**
     * Flash the reason and tell whether the user may save or send the care plan.
     *
     * @return bool
     */
    protected function guardPermission(): bool
    {
        $error = $this->permissionError();

        if ($error !== null) {
            Session::flash('error', $error);
        }

        return $error === null;
    }

    /**
     * Validate the form against the patient, encounter and facility, and fill the locked form fields the DTOs map from.
     *
     * @return array{personId: int, authorId: int, encounterId: int}
     * @throws ValidationException
     */
    protected function prepareForm(): array
    {
        $user = Auth::user();
        $legalEntity = legalEntity();
        $repository = Repository::carePlan();

        $person = $repository->findPatient((int) $this->personId);
        if ($person === null || !Str::isUuid((string) $person->uuid)) {
            throw ValidationException::withMessages(['form.patient' => __('validation.required', [
                'attribute' => __('care-plan.patient'),
            ])]);
        }

        $encounter = $repository->draftEncounter($this->form->encounter, $person, $user, $legalEntity);
        if ($encounter === null) {
            throw ValidationException::withMessages(['form.encounter' => __('validation.exists', [
                'attribute' => __('care-plan.encounter'),
            ])]);
        }

        $this->synchronizeSystemFields();
        $medicalRecords = $this->form->medicalRecords === []
            ? []
            : $repository->draftMedicalRecordLabels($person, $encounter, $user);
        $this->form->validateDraft(
            array_column($repository->doctors($legalEntity->id), 'uuid'),
            $repository->draftEpisodeUuids($person, $encounter, $user),
            array_keys($medicalRecords)
        );

        // The end can be earlier than the start on the same day, which the date rules of the form do not see
        $periodEnd = CarePlanData::periodEnd($this->form->periodEnd, $this->form);
        if ($periodEnd !== null && $periodEnd < CarePlanData::periodStart($this->form->periodStart, $this->form)) {
            throw ValidationException::withMessages(['form.periodEnd' => __('care-plan.period_end_before_start')]);
        }
        $repository->assertCategoryForEncounter($this->form->category, $encounter->uuid, $person->id);

        $addresses = $repository->encounterData($encounter->uuid, $person->id, $this->conditionUuid ?: null)['addresses'];
        if ($addresses === []) {
            throw ValidationException::withMessages(['form.category' => __('care-plan.category_diagnosis_unavailable')]);
        }

        $author = $user->getCarePlanWriterEmployee($this->form->termsOfService);
        if ($author === null || !Str::isUuid((string) $author->uuid)) {
            throw ValidationException::withMessages(['form.author' => __('care-plan.referral_api_no_active_employee')]);
        }

        $this->form->authorUuid = $author->uuid;
        $this->form->patientUuid = $person->uuid;
        $this->form->legalEntityUuid = $legalEntity->uuid;
        $this->form->addresses = $addresses;
        $this->form->medicalRecordLabels = $medicalRecords;

        return ['personId' => $person->id, 'authorId' => $author->id, 'encounterId' => $encounter->id];
    }

    /**
     * Keep the care plan locally as the save button does, and only then open the signature modal.
     * The same local record is used by sign(), since the document UUID does not change.
     *
     * @return void
     */
    public function startSigningProcess(): void
    {
        if (!$this->guardPermission()) {
            return;
        }

        try {
            $this->synchronizeSystemFields();
            $this->form->validate();
            $this->validateCategoryForSigning();
            // The care plan is kept locally before the KEP step, the same way as the save button does
            $this->storeLocally($this->prepareForm());
        } catch (ValidationException $exception) {
            $this->handleValidationFailed($exception);

            return;
        } catch (ClinicalStorageException $exception) {
            Session::flash('error', $exception->getMessage());

            return;
        }

        $this->showSignatureModal = true;
    }

    /**
     * Keep the care plan locally, sign its eHealth payload with KEP and send it to eHealth.
     * The submission is confirmed only when eHealth returns the care plan at once (201); when it creates
     * a job instead (202), the care plan stays pending until the job is followed by RemoteEHealthLinksProcessing.
     *
     * @param  string  $keyContainer  Key container in base64, passed by the signature modal
     * @param  string  $password  Password of the key container
     * @return void
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        if (!$this->guardPermission()) {
            $this->showSignatureModal = false;

            return;
        }

        try {
            $ids = $this->prepareForm();
            $validated = $this->form->validate($this->form->signingRules());
            $carePlan = $this->storeLocally($ids, forSubmission: true);
            $this->carePlanUuid = $this->form->uuid;

            $signedContent = signatureService()->signData(
                objectMapper()->map($this->form, CarePlanEhealth::class)->toArray(),
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId
            );

            $result = $this->submitClinicalOperation(
                $carePlan,
                ['status' => CarePlanStatus::PENDING->value],
                fn () => EHealth::carePlan()->create($this->form->patientUuid, [
                    'signed_data' => $signedContent,
                    'signed_data_encoding' => 'base64'
                ])
            );
        } catch (ValidationException $exception) {
            // An error of a signing field keeps the modal open, so the key can be fixed
            $this->handleValidationFailed(
                $exception,
                closeModal: !$exception->validator->errors()->hasAny(['form.knedp', 'form.keyContainer', 'form.password'])
            );

            return;
        } catch (ClinicalStorageException $exception) {
            Session::flash('error', $exception->getMessage());
            $this->showSignatureModal = false;

            return;
        } catch (SignatureException $exception) {
            $exception->handle('Error while signing care plan');
            $this->showSignatureModal = false;

            return;
        } catch (EHealthValidationException|EHealthResponseException|EHealthConnectionException $exception) {
            $exception->handle('Error while sending care plan to eHealth');
            $this->showSignatureModal = false;
            $this->showEHealthFieldError($exception);

            return;
        }

        if ($result !== null) {
            Session::flash('success', __('care-plan.submission_confirmed'));
        }

        $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan->id], navigate: true);
    }

    /**
     * eHealth reports some rules on another resource than the form field the user has to change.
     *
     * @param  EHealthValidationException|EHealthResponseException|EHealthConnectionException  $exception
     * @return void
     */
    protected function showEHealthFieldError(EHealthValidationException|EHealthResponseException|EHealthConnectionException $exception): void
    {
        if (!$exception instanceof EHealthValidationException) {
            return;
        }

        if ($exception->isCarePlanCategoryDiagnosisMismatch()) {
            $this->addError('form.category', __('errors.ehealth.messages.care_plan_category_diagnosis_mismatch'));
            $this->dispatch('scroll-to-element', selector: '#category');
        } elseif ($exception->isCarePlanPeriodEndBeforeStart()) {
            $this->addError('form.periodEnd', __('errors.ehealth.messages.period_end_before_start'));
            $this->dispatch('scroll-to-element', selector: '#period_end');
        }
    }

    /**
     * Re-resolve the care plan writer employee for the currently selected terms_of_service and
     * refresh the read-only author display field. eHealth ties the author to a specific
     * healthcare_service.providing_condition, so the effective author can change when the user
     * switches the terms of service.
     *
     * @return void
     */
    public function updatedFormTermsOfService(): void
    {
        $this->synchronizeSystemFields();
    }

    /**
     * Fill the form fields the user cannot change: the intent, the terms of service derived from
     * the class of the selected encounter, and the author resolved for these terms of service.
     *
     * @return void
     */
    protected function synchronizeSystemFields(): void
    {
        $this->form->intent = 'order';
        $this->form->termsOfService = Repository::carePlan()->encounterTermsOfService(
            $this->form->encounter,
            (int) $this->personId
        );
        $this->refreshAuthorDisplay();
    }

    /**
     * Reload the category codes allowed for the selected encounter and keep the selected category only when it is still allowed.
     * A single allowed category is selected automatically.
     *
     * @return void
     */
    protected function refreshCategoryOptions(): void
    {
        $this->resolveEncounterData();
        $this->allowedCategoryCodes = Repository::carePlan()->categoryCodesForEncounter($this->form->encounter, (int) $this->personId);
        $this->resetValidation('form.category');
        if (!in_array($this->form->category, $this->allowedCategoryCodes, true)) {
            $this->form->category = count($this->allowedCategoryCodes) === 1 ? $this->allowedCategoryCodes[0] : '';
        }
    }

    /**
     * Make sure the selected category matches the diagnoses of the selected encounter before the KEP step.
     *
     * @return void
     * @throws ValidationException
     */
    protected function validateCategoryForSigning(): void
    {
        Repository::carePlan()->assertCategoryForEncounter($this->form->category, $this->form->encounter, (int) $this->personId);
    }

    /**
     * Show the full name of the employee who will author the care plan for the selected terms of service.
     * The displayed name is left as is when no such employee is found.
     *
     * @return void
     */
    protected function refreshAuthorDisplay(): void
    {
        $employee = Auth::user()?->getCarePlanWriterEmployee($this->form->termsOfService ?: null);
        if ($employee) {
            $party = $employee->party;
            $this->form->author = implode(' ', array_filter([
                $party?->last_name, $party?->first_name, $party?->second_name,
            ]));
        }
    }

    /**
     * Load the possible co-authors of the legal entity and the dictionaries of the form.
     * A dictionary failure is reported and logged, so the page still opens without the categories.
     *
     * @return void
     */
    protected function loadDoctorsAndDictionaries(): void
    {
        // Load doctors for co-authors
        $legalEntity = legalEntity();
        if ($legalEntity) {
            $this->doctors = Repository::carePlan()->doctors($legalEntity->id);
        }

        // Load dictionaries via FormTrait pattern
        try {
            $this->getDictionary();
            $this->categories = $this->dictionaries['eHealth/care_plan_categories'] ?? [];
        } catch (Exception $exception) {
            report($exception);
            Log::warning('CarePlanCreate: failed to load dictionaries: ' . $exception->getMessage());
        }
    }

    /**
     * Load the patient's authentication methods from eHealth.
     *
     * These identify how the patient confirms consent, so they may only come from the
     * registry — a local fallback would fabricate legally significant data.
     *
     * @param  string  $personUuid  eHealth UUID of the patient
     * @return void
     */
    protected function loadPatientAuthMethods(string $personUuid): void
    {
        try {
            $this->authMethods = EHealth::person()->getAuthMethods($personUuid)->validate();
        } catch (Exception $e) {
            $this->authMethods = [];

            Log::channel('e_health_errors')->error('CarePlanCreate: failed to load patient auth methods', [
                'person_uuid' => $personUuid,
                'exception' => $e->getMessage(),
            ]);

            Session::flash('error', __('care-plan.auth_methods_unavailable'));
        }
    }

    /**
     * Show a validation failure: flash its first message, keep the errors under their fields
     * and scroll to the first invalid field.
     *
     * @param  ValidationException  $exception
     * @param  bool  $closeModal  Whether the signature modal is closed as well
     * @return void
     */
    protected function handleValidationFailed(ValidationException $exception, bool $closeModal = false): void
    {
        $message = $exception->validator->errors()->first() ?: (__('validation.failed'));

        Session::flash('error', $message);
        $this->setErrorBag($exception->validator->getMessageBag());

        $firstKey = (string) array_key_first($exception->validator->errors()->messages());
        $selector = match ($firstKey) {
            'form.category', 'category' => '#category',
            'form.periodEnd', 'periodEnd' => '#period_end',
            'form.periodStart', 'periodStart' => '#period_start',
            default => null,
        };

        if ($selector !== null) {
            $this->dispatch('scroll-to-element', selector: $selector);
        } else {
            $this->dispatch('scroll-to-error');
        }

        if ($closeModal) {
            $this->showSignatureModal = false;
        }
    }

    /**
     * Look up a NEW care_plan approval on the patient-scoped eHealth endpoint.
     *
     * GET /api/approvals is rejected by Cloudflare WAF; list by patient instead.
     *
     * @param  string  $carePlanUuid
     * @return array<string, mixed>|null  The approval granting this care plan, otherwise the first one listed; null on failure
     */
    protected function findNewCarePlanApproval(string $carePlanUuid): ?array
    {
        $patientUuid = $this->patientUuid ?: $this->uuid;
        if ($patientUuid === '' || $carePlanUuid === '') {
            return null;
        }

        try {
            // GET /api/patients/{id}/approvals rejects `status` (422 additional properties).
            $response = EHealth::approval()->getPatientApprovals($patientUuid, [
                'granted_resource_type' => 'care_plan',
                'granted_resources' => $carePlanUuid,
            ]);
            $approvals = $response->validate();
            $approvalsData = is_array($approvals) ? ($approvals['data'] ?? $approvals) : [];
            if (!is_array($approvalsData) || $approvalsData === []) {
                return null;
            }

            foreach ($approvalsData as $approval) {
                if (!is_array($approval)) {
                    continue;
                }

                foreach ($approval['granted_resources'] ?? [] as $resource) {
                    if (($resource['identifier']['value'] ?? null) === $carePlanUuid) {
                        return $approval;
                    }
                }
            }

            $first = $approvalsData[0] ?? null;

            return is_array($first) ? $first : null;
        } catch (Exception $exception) {
            Log::warning('CarePlanCreate: Failed to fetch approvals: '.$exception->getMessage());

            return null;
        }
    }

    /**
     * Continue the activation of a care plan sent earlier: confirm an existing approval
     * or start a new one with the patient's authentication method.
     * Inpatient care plans of this facility create the approval without the patient's confirmation.
     *
     * @return void
     */
    public function openActivationManually(): void
    {
        $carePlan = $this->carePlanUuid
            ? Repository::carePlan()->findByUuid($this->carePlanUuid, (int) legalEntity()->id, $this->personId)
            : null;

        if ($carePlan === null || !$this->guardApprovalAccess($carePlan)) {
            return;
        }

        if ($this->shouldSkipPatientAuthUi($carePlan)) {
            $this->createApproval('');

            return;
        }

        if (!$this->approvalId && $this->carePlanUuid) {
            $matchedApproval = $this->findNewCarePlanApproval($this->carePlanUuid);
            $this->approvalId = $matchedApproval['id'] ?? null;
            if (is_array($matchedApproval)) {
                $this->currentAuthMethod = $matchedApproval['authentication_method_current'] ?? $this->currentAuthMethod;
            }
        }

        if ($this->approvalId) {
            try {
                $result = app(CarePlanApprovalService::class)->pendingConfirmation($this->patientUuid, $this->approvalId);
                if ($result->isGranted()) {
                    Session::flash('success', __('care-plan.approval_verified'));
                    $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan->id], navigate: true);

                    return;
                }
                $this->currentAuthMethod = $result->authMethod;
                $this->openAuthModal();
            } catch (Throwable $exception) {
                Session::flash('error', __('care-plan.approval_result_unavailable'));
            }
        } else {
            $this->openMethodSelectionModal();
        }
    }

    /**
     * Load the patient's authentication methods and open the modal to choose one for the approval.
     * Inpatient care plans of this facility skip the modal and create the approval at once.
     *
     * @return void
     */
    public function openMethodSelectionModal(): void
    {
        $carePlan = $this->carePlanUuid
            ? Repository::carePlan()->findByUuid($this->carePlanUuid, (int) legalEntity()->id, $this->personId)
            : null;

        if ($carePlan === null || !$this->guardApprovalAccess($carePlan)) {
            return;
        }

        if ($this->shouldSkipPatientAuthUi($carePlan)) {
            $this->createApproval('');

            return;
        }

        if (!empty($this->form->periodEnd)) {
            Session::flash('error', __('care-plan.period_end_warning'));
        }

        try {
            $this->authMethods = EHealth::person()->getAuthMethods($this->patientUuid)->validate();
            $this->showMethodSelectionModal = true;
        } catch (Exception $e) {
            Log::error('CarePlanCreate: failed to load auth methods: ' . $e->getMessage());
            Session::flash('error', __('care-plan.approval_auth_methods_unavailable'));
        }
    }

    /**
     * Create the approval with the authentication method the user has chosen in the modal.
     *
     * @param  string  $methodUuid  eHealth ID of the patient's authentication method
     * @return void
     */
    public function selectAuthMethod(string $methodUuid): void
    {
        $carePlan = $this->carePlanForSms();
        if (!$this->guardApprovalAccess($carePlan)) {
            return;
        }
        $this->currentAuthMethod = $this->selectedApprovalAuthMethod($methodUuid);
        $this->showMethodSelectionModal = false;
        $this->createApproval($methodUuid);
    }

    /**
     * Request an approval that grants the employee write access to the care plan.
     * The flow splits by the eHealth answer: an asynchronous job is polled by checkApprovalJobStatus(),
     * an approval waiting for the patient opens the confirmation modal, and a granted one returns to the care plan.
     *
     * @param  string  $methodUuid  eHealth ID of the patient's authentication method, empty when no confirmation is needed
     * @return void
     */
    protected function createApproval(string $methodUuid): void
    {
        try {
            // Resolve the employee UUID that will be granted access.
            // Priority: explicitly selected doctor on the form → authenticated user's DOCTOR/SPECIALIST employee.
            // If neither resolves, skip approval creation and instruct the user to create it manually.
            $employeeUuid = (!empty($this->form->doctor) ? $this->form->doctor : null)
                ?? Auth::user()?->getCarePlanWriterEmployee($this->form->termsOfService ?: null)?->uuid;

            if (!$employeeUuid) {
                $carePlan = Repository::carePlan()->findByUuid($this->carePlanUuid, (int) legalEntity()->id, $this->personId);
                session()->flash('info', __('care-plan.approval_employee_unresolved'));
                $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan?->id ?? $this->carePlanUuid], navigate: true);

                return;
            }

            $carePlan = Repository::carePlan()->findByUuid($this->carePlanUuid, (int) legalEntity()->id, $this->personId) ?? abort(404);
            $approvalService = app(CarePlanApprovalService::class);
            $skipsOtp = $this->shouldSkipPatientAuthUi($carePlan);

            $result = $approvalService->create(
                carePlan: $carePlan,
                patientUuid: $this->patientUuid,
                employeeUuid: $employeeUuid,
                accessLevel: 'write',
                authorizeWith: $skipsOtp ? null : ($methodUuid ?: null),
                user: Auth::user(),
                bearerToken: Session::get(config('ehealth.api.oauth.bearer_token')),
            );

            if ($result->isAsync()) {
                $this->approvalId = $result->approvalId;
                $this->pollingLinkId = $result->pollingLinkId;
                $this->isPolling = true;

                return;
            }

            $this->approvalId = $result->approvalId;

            if ($result->requiresConfirmation() && !$skipsOtp) {
                $this->currentAuthMethod = $result->authMethod ?? $this->currentAuthMethod;
                $this->openAuthModal();

                return;
            }

            Session::flash('success', $skipsOtp
                ? __('care-plan.approval_inpatient_granted')
                : __('care-plan.care_plan_activated'));
            $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan->id], navigate: true);
        } catch (Exception $e) {
            Log::error('CarePlanCreate: failed to create approval: ' . $e->getMessage());
            $msg = __('care-plan.approval_request_failed', ['message' => $e->getMessage()]);
            Session::flash('error', $msg);
        }
    }

    /**
     * Called by wire:poll.2s while $isPolling === true.
     * Follow the asynchronous approval job until eHealth finishes it, then confirm the approval
     * with the patient or return to the care plan when no confirmation is needed.
     *
     * @return void
     */
    public function checkApprovalJobStatus(): void
    {
        if (!$this->isPolling || !$this->pollingLinkId) {
            return;
        }

        $status = app(CarePlanApprovalService::class)->resolveAsyncJob($this->pollingLinkId);

        if ($status->isPending()) {
            return;
        }

        $this->isPolling = false;
        $this->pollingLinkId = null;

        if ($status->isFailed()) {
            $msg = $status->errorMessage ?: __('care-plan.approval_job_failed');
            Session::flash('error', $msg);

            return;
        }

        if ($status->approvalId) {
            $this->approvalId = $status->approvalId;
        }

        $carePlan = Repository::carePlan()->findByUuid($this->carePlanUuid, (int) legalEntity()->id, $this->personId);
        $skipsOtp = $this->shouldSkipPatientAuthUi($carePlan);

        if ($status->requiresConfirmation() && !$skipsOtp) {
            $this->currentAuthMethod = $status->authMethod ?? $this->currentAuthMethod;
            $this->openAuthModal();

            return;
        }

        Session::flash('success', $skipsOtp
            ? __('care-plan.approval_inpatient_granted')
            : __('care-plan.care_plan_activated'));
        $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan?->id ?? $this->carePlanUuid], navigate: true);
    }

    /**
     * Load the patient's encounters which may be chosen for the care plan.
     *
     * @return void
     */
    protected function loadAvailableEncounters(): void
    {
        $this->availableEncounters = $this->personId ? Repository::carePlan()->encounterChoices($this->personId) : [];
    }

    /**
     * Refill the fields that depend on the selected encounter: the system fields, the default title,
     * the episode of the encounter, its diagnoses and the allowed categories.
     *
     * @param  string|null  $value  UUID of the selected encounter, empty when the selection is cleared
     * @return void
     */
    public function updatedFormEncounter($value): void
    {
        $this->synchronizeSystemFields();
        if ($value) {
            $encounter = Repository::carePlan()->findEncounter($value, $this->personId);
            if ($encounter) {
                if (empty($this->form->title)) {
                    $date = $encounter->period?->start ? Carbon::parse($encounter->period->start)->format('d.m.Y') : now()->format('d.m.Y');
                    $this->form->title = __('care-plan.default_title', ['date' => $date]);
                }

                if ($encounter->episode?->value) {
                    $episode = Repository::carePlan()->findEpisode($encounter->episode->value);
                    if ($episode) {
                        $this->form->episodes = [
                            [
                                'uuid' => $episode->uuid,
                                'name' => $episode->name,
                                'date' => $episode->period?->start ? Carbon::parse($episode->period->start)->format('d.m.Y') : '',
                            ]
                        ];
                    }
                } else {
                    $this->form->episodes = [];
                }

                $this->diagnoses = $this->buildDiagnosesForUi($encounter);
            }
        } else {
            $this->diagnoses = [];
            $this->form->episodes = [];
        }
        $this->refreshCategoryOptions();
    }

    /**
     * Build the UI list of diagnoses for an encounter. EncounterDiagnose::condition() resolves to
     * the Identifier row (its uuid lives in ->value), not the actual Condition, so we look the
     * Condition up locally and, if missing, fetch and store it from eHealth on the fly.
     *
     * @param  Encounter  $encounter
     * @return array<int, array{date: string, name: string}>
     */
    protected function buildDiagnosesForUi(Encounter $encounter): array
    {
        return $encounter->diagnoses->map(function ($d) {
            $conditionUuid = $d->condition?->value;
            $actualCondition = null;
            if ($conditionUuid) {
                $actualCondition = Repository::carePlan()->findCondition($conditionUuid, $this->personId);
                if (!$actualCondition) {
                    Log::info('CarePlanCreate: condition not found in local SQL DB, attempting to fetch from eHealth', [
                        'condition_uuid' => $conditionUuid
                    ]);
                    try {
                        $conditionData = EHealth::condition()->getById($this->uuid, $conditionUuid)->validate();
                        MedicalEventsRepository::condition()->store([Arr::toCamelCase($conditionData)], Repository::carePlan()->findPatient($this->personId));
                        $actualCondition = Repository::carePlan()->findCondition($conditionUuid, $this->personId);
                    } catch (Exception $e) {
                        Log::error('CarePlanCreate: failed to fetch condition from eHealth', [
                            'condition_uuid' => $conditionUuid,
                            'error' => $e->getMessage()
                        ]);
                    }
                }
            }

            return [
                'date' => $actualCondition?->asserted_date
                    ? Carbon::parse($actualCondition->asserted_date)->format('d.m.Y')
                    : '-',
                'name' => ($actualCondition?->code?->text ?: null)
                    ?? ($actualCondition?->code?->coding?->first()?->code ?: null)
                    ?? '-',
            ];
        })->toArray();
    }

    /**
     * Verify the SMS code or confirm offline document verification.
     * The care plan becomes active for the employee only after eHealth confirms the approval.
     *
     * @return void
     */
    public function verify(): void
    {
        if ($this->isSmsResending) {
            Session::flash('info', __('care-plan.sms_resend_processing'));

            return;
        }
        $plan = $this->carePlanForSms();
        if (!$this->guardApprovalAccess($plan)) {
            return;
        }
        app(MedicalRequestOwnership::class)->approvalForCarePlan($plan, $this->approvalId ?? '');
        $this->validate($this->approvalVerificationRules(), $this->approvalVerificationMessages());

        try {
            $response = app(CarePlanApprovalService::class)->verify(
                $this->patientUuid,
                $this->approvalId,
                $this->isOfflineAuthMethod() ? null : (int) $this->verificationCode,
            );

            if ($response->successful()) {
                $this->closeAuthModal();
                Session::flash('success', __('care-plan.care_plan_activated'));
                $carePlan = Repository::carePlan()->findByUuid($this->carePlanUuid, (int) legalEntity()->id, $this->personId);
                $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan?->id ?? $this->carePlanUuid], navigate: true);
            }
        } catch (Exception $e) {
            Log::warning('Care plan approval confirmation failed', ['exceptionType' => $e::class, 'statusCode' => $e->getCode()]);
            $message = $e instanceof EHealthValidationException ? $e->getFormattedMessage()
                : ($e instanceof EHealthResponseException && Approval::errorMessage($e->response) === 'Invalid verification code'
                    ? __('errors.ehealth.messages.invalid_verification_code') : __('care-plan.approval_verify_error'));
            $this->addError('verificationCode', $message);
            Session::flash('error', $message);
        }
    }

    /**
     * Local care plan of the approval being confirmed, scoped to the legal entity and the patient.
     *
     * @return CarePlan
     */
    protected function carePlanForSms(): CarePlan
    {
        $plan = Repository::carePlan()->findByUuid((string) $this->carePlanUuid, (int) legalEntity()->id, $this->personId);
        abort_unless($plan instanceof CarePlan, 404);

        return $plan;
    }

    /**
     * Return to the care plan when eHealth reports that its approval is already granted.
     *
     * @return void
     */
    protected function onSmsApprovalAlreadyGranted(): void
    {
        $this->redirectRoute('care-plans.show', [legalEntity(), $this->carePlanForSms()->id], navigate: true);
    }

    /**
     * Initialize the component.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        // Handled by BasePatientComponent for id, uuid, patientFullName
        $this->patientUuid = $this->uuid;
    }

    /**
     * Resolve the person local ID from uuid.
     *
     * @return int|null
     */
    protected function resolvePersonId(): ?int
    {
        return $this->personId;
    }

    /**
     * Local data of the selected encounter the care plan is built from.
     * The diagnoses are built first, so the conditions missing locally are fetched from eHealth and stored.
     *
     * @return array{id: int|null, addresses: list<array<string, mixed>>, period_start: string|null}
     */
    protected function resolveEncounterData(): array
    {
        if (!$this->form->encounter) {
            return ['id' => null, 'addresses' => [], 'period_start' => null];
        }
        $encounter = Repository::carePlan()->findEncounter($this->form->encounter, $this->personId);
        if ($encounter) {
            $this->buildDiagnosesForUi($encounter);
        }

        return Repository::carePlan()->encounterData($this->form->encounter, $this->personId, $this->conditionUuid ?: null);
    }

    /**
     * INPATIENT plans at this facility skip the SMS / method-selection step.
     * OUTPATIENT (typical PMD) still requires patient OTP.
     *
     * @param  CarePlan|null  $carePlan  Local care plan, null when it is not stored yet
     * @return bool
     */
    protected function shouldSkipPatientAuthUi(?CarePlan $carePlan): bool
    {
        if ($carePlan && app(CarePlanApprovalService::class)->skipsPatientOtp($carePlan)) {
            return true;
        }

        if (strtoupper((string) $this->form->termsOfService) !== CarePlanTermsOfService::INPATIENT->value) {
            return false;
        }

        $legalEntity = legalEntity();
        if ($legalEntity === null) {
            return false;
        }

        if ($carePlan === null || $carePlan->legalEntityId === null) {
            return true;
        }

        return (int) $carePlan->legalEntityId === (int) $legalEntity->id;
    }

    /**
     * Whether the author has an active employee role for a healthcare service with these terms of service.
     *
     * @param  Employee  $author
     * @param  string  $termsOfService  INPATIENT or OUTPATIENT
     * @return bool
     */
    protected function authorHasActiveRoleForTermsOfService(Employee $author, string $termsOfService): bool
    {
        return Repository::carePlan()->authorHasActiveRoleForTermsOfService($author, $termsOfService);
    }

    /**
     * Log whether the author may write a care plan with these terms of service, to investigate eHealth author errors.
     *
     * @param  Employee|null  $author
     * @param  string  $termsOfService  INPATIENT or OUTPATIENT
     * @return void
     */
    protected function logCarePlanAuthorRoleDebug(?Employee $author, string $termsOfService): void
    {
        Log::debug('Care Plan author role validation', ['employeeUuid' => $author?->uuid, 'termsOfService' => $termsOfService, 'hasMatchingRole' => $author !== null && $this->authorHasActiveRoleForTermsOfService($author, $termsOfService)]);
    }
}
