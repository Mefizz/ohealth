<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Classes\eHealth\Api\Approval as ApprovalApi;
use App\Classes\eHealth\Api\Responses\Collections\ApprovalDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\Approval\EhealthCreate as EhealthCreateData;
use App\Dto\Approval\ModelRequest as ModelRequestData;
use App\Enums\CarePlanStatus;
use App\Enums\JobStatus;
use App\Enums\MedicalEvents\ApprovalOperation;
use App\Enums\Person\AuthenticationMethod;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\CarePlan\Forms\CarePlanApprovalForm;
use App\Models\CarePlan;
use App\Models\EhealthLink;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Approval;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\LogsExceptions;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

/**
 * Approvals of a signed care plan: requesting, confirming by the patient and cancelling them.
 */
class CarePlanApprovals extends Component
{
    use LogsExceptions;

    /**
     * Local ID of the care plan.
     *
     * @var int
     */
    #[Locked]
    public int $carePlanId;

    public CarePlanApprovalForm $form;

    /**
     * Authentication methods of the patient as eHealth keeps them.
     *
     * @var array
     */
    #[Locked]
    public array $authMethods = [];

    public bool $showMethodSelectionModal = false;

    public bool $showAuthModal = false;

    /**
     * eHealth ID of the approval being confirmed.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $approvalUuid = null;

    /**
     * Authentication method the approval is confirmed with.
     *
     * @var array
     */
    #[Locked]
    public array $confirmationMethod = [];

    /**
     * Local ID of the followed request to create, confirm or cancel an approval.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $requestLinkId = null;

    /**
     * Local ID of the followed request to send the code again.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $smsLinkId = null;

    #[Locked]
    public bool $smsResent = false;

    /**
     * Whether a new approval is requested once the previous one is cancelled.
     *
     * @var bool
     */
    #[Locked]
    public bool $isReplacing = false;

    public function mount(CarePlan $carePlan): void
    {
        $this->carePlanId = $carePlan->id;
        $this->selectDefaultEmployee();
        $this->requestLinkId = $this->approvals->first(
            static fn(Approval $approval): bool => $approval->inpatientAccessStatus() === JobStatus::PENDING,
        )?->latestAccessLink()->id;
    }

    /**
     * Care plan the approvals belong to.
     *
     * @return CarePlan
     */
    #[Computed]
    public function carePlan(): CarePlan
    {
        return CarePlan::readableFor(Auth::user(), legalEntity())
            ->with(['person', 'termsOfServiceConcept.coding', 'managingOrganization'])
            ->findOrFail($this->carePlanId);
    }

    /**
     * Approvals that open the care plan or wait for a confirmation. The ones of the patient are listed once confirmed,
     * since they are confirmed on the page of the patient.
     *
     * @return Collection<int, Approval>
     */
    #[Computed]
    public function approvals(): Collection
    {
        return Approval::openingCarePlan($this->carePlan)
            ->reusable()
            ->where(fn(Builder $approval): Builder => $approval
                ->whereMorphedTo('approvable', $this->carePlan)
                ->orWhere('is_verified', true))
            ->with(['grantedTo', 'ehealthLinks.job'])
            ->latest('id')
            ->get();
    }

    /**
     * Employees of the current legal entity who can get the access, names with positions keyed by eHealth IDs.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function employees(): array
    {
        return Employee::carePlanApprovalRecipients(legalEntity())
            ->with('party')
            ->get()
            ->mapWithKeys(static fn(Employee $employee): array => [
                $employee->uuid => trim($employee->fullName) . ' (' . $employee->positionLabel() . ')',
            ])
            ->all();
    }

    /**
     * Whether the care plan is an inpatient one, so the patient does not confirm its approvals.
     *
     * @return bool
     */
    #[Computed]
    public function isInpatient(): bool
    {
        return $this->carePlan->isInpatientOf(legalEntity());
    }

    /**
     * Whether the care plan is closed, so its approvals can only be cancelled.
     *
     * @return bool
     */
    #[Computed]
    public function isReadOnly(): bool
    {
        return CarePlanStatus::fromStored($this->carePlan->status)->isTerminal();
    }

    /**
     * Whether the selected employee already has the access.
     *
     * @return bool
     */
    #[Computed]
    public function hasSelectedEmployeeAccess(): bool
    {
        return $this->approvals->contains(
            fn(Approval $approval): bool => $approval->grantedTo?->value === $this->form->employeeUuid && $approval->grantsAccess(),
        );
    }

    /**
     * Whether the approval is confirmed with documents instead of a code.
     *
     * @return bool
     */
    #[Computed]
    public function isOffline(): bool
    {
        return AuthenticationMethod::confirmationMethod($this->confirmationMethod) === AuthenticationMethod::OFFLINE;
    }

    /**
     * Reload the approvals after a synchronization of the care plan.
     *
     * @return void
     */
    #[On('refreshApprovals')]
    public function refreshApprovals(): void
    {
        unset($this->carePlan, $this->approvals, $this->isInpatient, $this->isReadOnly, $this->hasSelectedEmployeeAccess);
    }

    /**
     * Load the authentication methods of the patient and preselect the one with a code.
     *
     * @return void
     */
    public function loadAuthMethods(): void
    {
        if ($this->authMethods !== [] || $this->isInpatient || !$this->isRequestable()) {
            return;
        }

        $person = $this->carePlan->person;

        try {
            $methods = EHealth::person()->getAuthMethods($person->uuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while loading authentication methods for an approval of a care plan');

            return;
        } catch (ValidationException) {
            Session::flash('error', __('care-plan.approval_result_unavailable'));

            return;
        }

        $confidants = $person->confidantPersons()->with('person')->get()->pluck('person')->filter()->keyBy('uuid');

        $this->authMethods = collect($methods)
            ->filter(static fn(array $method): bool => $method['type'] !== AuthenticationMethod::NA->value
                && (empty($method['ehealth_ended_at']) || now()->lt($method['ehealth_ended_at'])))
            ->map(static function (array $method) use ($confidants): array {
                $confidant = $confidants->get($method['value'] ?? '');

                return $confidant === null
                    ? $method
                    : ['confidant_person' => ['name' => $confidant->fullName, 'tax_id' => $confidant->taxId], ...array_filter($method)];
            })
            ->values()
            ->all();

        if ($this->form->authMethodUuid === '') {
            $method = array_find($this->authMethods, static fn(array $method): bool => $method['type'] === AuthenticationMethod::OTP->value);
            $this->form->authMethodUuid = ($method ?? ($this->authMethods[0] ?? []))['uuid'] ?? '';
        }
    }

    /**
     * Request the access for the current user: at once to an inpatient care plan, otherwise after a method is selected.
     *
     * @return void
     */
    #[On('request-care-plan-approval')]
    public function open(): void
    {
        if (!$this->isRequestable()) {
            $this->flashUnavailable();

            return;
        }

        $this->selectDefaultEmployee();

        if ($this->isInpatient) {
            $this->createApproval();

            return;
        }

        $this->loadAuthMethods();
        $this->showMethodSelectionModal = $this->authMethods !== [];
    }

    /**
     * Request the approval confirmed with the selected authentication method.
     *
     * @param  string  $authMethodUuid
     * @return void
     * @throws ValidationException
     */
    public function selectAuthMethod(string $authMethodUuid): void
    {
        $this->form->authMethodUuid = $authMethodUuid;
        $this->createApproval();
    }

    /**
     * Request an approval for the selected employee, or go on with the one the employee is already waiting for.
     *
     * @return void
     * @throws ValidationException
     */
    public function createApproval(): void
    {
        if (!$this->isRequestable()) {
            $this->flashUnavailable();

            return;
        }

        $this->loadAuthMethods();
        $this->form->validate($this->form->requestRules($this->isInpatient ? null : array_column($this->authMethods, 'uuid')));
        $this->showMethodSelectionModal = false;

        if ($this->isInpatient) {
            $this->form->authMethodUuid = '';
        }

        $data = objectMapper()->map($this->form, ModelRequestData::class);
        $data->accessLevel = $this->carePlan->isManagedBy(legalEntity()) ? Approval::ACCESS_WRITE : Approval::ACCESS_READ;

        if ($this->resumeRequested($data)) {
            return;
        }

        try {
            $link = Repository::approval()->saveRequest(
                $data,
                $this->carePlan,
                $this->isInpatient ? ApprovalOperation::INPATIENT_ACCESS : ApprovalOperation::REQUEST,
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Requested approval of a care plan is not stored');

            return;
        }

        if ($link === null) {
            Session::flash('info', __('care-plan.approval_access_processing'));
        } elseif ($this->isInpatient) {
            $this->queueInpatientAccess($link);
        } else {
            $this->sendRequest($link);
        }
    }

    /**
     * Go on with an approval that is not confirmed yet.
     *
     * @param  string  $approvalUuid
     * @return void
     */
    public function resumeApproval(string $approvalUuid): void
    {
        if (!$this->isRequestable()) {
            $this->flashUnavailable();

            return;
        }

        $approval = $this->carePlan->approvals()->whereUuid($approvalUuid)->first();

        if ($approval === null) {
            Session::flash('error', __('care-plan.approval_result_unavailable'));
        } elseif ($approval->isRequestPending()) {
            $this->follow($approval->latestAccessLink());
        } elseif ($this->isInpatient) {
            $this->confirmInpatientAccess($approval);
        } else {
            $details = $this->refreshApproval($approval);

            if ($approval->grantsAccess()) {
                $this->finishRequest('care-plan.approval_verified');
            } elseif ($details !== null) {
                $this->openConfirmation($approval, $details);
            }
        }
    }

    /**
     * Cancel an approval that is not confirmed yet and request a new one for the same employee.
     *
     * @param  string  $approvalUuid
     * @return void
     * @throws ValidationException
     */
    public function recreateApproval(string $approvalUuid): void
    {
        if (!$this->isRequestable()) {
            $this->flashUnavailable();

            return;
        }

        $approval = $this->findCancellable($approvalUuid);

        if ($approval === null) {
            return;
        }

        $this->form->employeeUuid = $approval->grantedTo->value;
        $this->loadAuthMethods();
        $this->form->validate($this->form->requestRules($this->isInpatient ? null : array_column($this->authMethods, 'uuid')));

        $this->isReplacing = true;
        $this->sendCancellation($approval);
    }

    /**
     * Cancel an approval, also of a closed care plan.
     *
     * @param  string  $approvalUuid
     * @return void
     * @throws ValidationException
     */
    public function cancelApproval(string $approvalUuid): void
    {
        $approval = $this->findCancellable($approvalUuid);

        if ($approval !== null) {
            $this->isReplacing = false;
            $this->sendCancellation($approval);
        }
    }

    /**
     * Confirm the approval with the code from the SMS or with the checked documents.
     *
     * @return void
     * @throws ValidationException
     */
    public function verify(): void
    {
        if ($this->smsLinkId !== null) {
            Session::flash('info', __('care-plan.sms_resend_processing'));

            return;
        }

        if (!$this->isRequestable()) {
            $this->showAuthModal = false;
            $this->flashUnavailable();

            return;
        }

        $confirmation = AuthenticationMethod::confirmationMethod($this->confirmationMethod);
        $approval = $this->carePlan->approvals()->whereUuid($this->approvalUuid)->first();

        if ($confirmation === null || $approval === null) {
            $this->showAuthModal = false;
            Session::flash('error', __('care-plan.approval_result_unavailable'));

            return;
        }

        $this->form->validate($this->form->confirmationRules($confirmation));
        $this->sendConfirmation(
            $approval,
            $confirmation === AuthenticationMethod::OFFLINE ? [] : ['code' => (int) $this->form->verificationCode],
        );
    }

    /**
     * Send the code to the patient again. eHealth allows it once in several minutes.
     *
     * @return void
     */
    public function resendSms(): void
    {
        $approval = $this->carePlan->approvals()->whereUuid($this->approvalUuid)->first();

        if ($approval === null
            || $this->smsLinkId !== null
            || AuthenticationMethod::confirmationMethod($this->confirmationMethod) !== AuthenticationMethod::OTP
            || !$this->isRequestable()) {
            return;
        }

        if ($approval->isSmsResent()) {
            $this->smsResent = true;
            $this->showCodeError(__('validation.sms_already_resent'));

            return;
        }

        $this->sendSmsAgain($approval);
    }

    /**
     * Show the result of the followed request once eHealth has processed it.
     *
     * @return void
     * @throws ValidationException
     */
    public function checkApprovalJobStatus(): void
    {
        $link = EhealthLink::with(['job', 'linkable'])->find($this->requestLinkId);

        if ($link === null || $link->status === JobStatus::PENDING->value) {
            return;
        }

        $this->requestLinkId = null;
        $operation = $link->approvalOperation();

        if ($link->status !== JobStatus::PROCESSED->value) {
            $this->isReplacing = false;
            $this->flashRejected($link);
        } elseif ($operation === ApprovalOperation::CANCEL) {
            $this->finishCancellation();
        } elseif ($link->linkable->grantsAccess()) {
            $this->finishRequest($operation->isInpatient() ? 'care-plan.approval_inpatient_granted' : 'care-plan.approval_created');
        } else {
            $this->openConfirmation($link->linkable, new ApprovalDetails($link->job->response_data));
        }
    }

    /**
     * Show whether the code has been sent again once eHealth has processed the request.
     *
     * @return void
     */
    public function checkSmsResendStatus(): void
    {
        $link = EhealthLink::find($this->smsLinkId);

        if ($link === null || $link->status === JobStatus::PENDING->value) {
            return;
        }

        $this->smsLinkId = null;
        $this->showSmsResult($link->status === JobStatus::PROCESSED->value);
    }

    /**
     * Render the approvals.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.care-plan-approvals');
    }

    /**
     * Whether the user can request and confirm approvals of the care plan, checked in the stored care plan.
     *
     * @return bool
     */
    protected function isRequestable(): bool
    {
        return CarePlan::approvalRequestableBy(Auth::user(), legalEntity())->whereKey($this->carePlanId)->exists();
    }

    /**
     * Select the employee the user writes care plans as, or the only employee there is.
     *
     * @return void
     */
    protected function selectDefaultEmployee(): void
    {
        $writerUuid = Auth::user()->getCarePlanWriterEmployee($this->carePlan->termsOfServiceCode())?->uuid;

        if (isset($this->employees[$writerUuid ?? ''])) {
            $this->form->employeeUuid = $writerUuid;
        } elseif (count($this->employees) === 1) {
            $this->form->employeeUuid = array_key_first($this->employees);
        }
    }

    /**
     * Go on with the approval the employee already has or is waiting for instead of requesting another one.
     *
     * @param  ModelRequestData  $data
     * @return bool False when a new approval has to be requested
     */
    protected function resumeRequested(ModelRequestData $data): bool
    {
        $approval = $this->carePlan->approvals()
            ->grantedToEmployee($data->grantedTo->identifier->value)
            ->whereAccessLevel($data->accessLevel)
            ->reusable()
            ->orderByDesc('is_verified')
            ->latest('id')
            ->first();

        if ($approval === null) {
            return false;
        }

        if ($approval->grantsAccess()) {
            $this->finishRequest('care-plan.approval_created');

            return true;
        }

        if ($approval->isRequestPending()) {
            $this->follow($approval->latestAccessLink());

            return true;
        }

        if ($this->isInpatient) {
            $this->confirmInpatientAccess($approval);

            return true;
        }

        $details = $this->refreshApproval($approval);

        if ($approval->grantsAccess()) {
            $this->finishRequest('care-plan.approval_created');

            return true;
        }

        if ($details !== null && $approval->awaitsConfirmation() && $approval->authorizeWith === $data->authorizeWith) {
            $this->openConfirmation($approval, $details);

            return true;
        }

        return $details === null && $approval->awaitsConfirmation();
    }

    /**
     * Read the approval from eHealth and store it. An approval eHealth does not have is no longer available.
     *
     * @param  Approval  $approval
     * @return ApprovalDetails|null Null when the details are not received
     */
    protected function refreshApproval(Approval $approval): ?ApprovalDetails
    {
        try {
            $details = EHealth::approval()->getApprovalDetails($this->carePlan->person->uuid, $approval->uuid)->validate();
            Repository::approval()->sync($details, $this->carePlan, $approval);
            $approval->refresh();

            return $details;
        } catch (EHealthResponseException $exception) {
            if ($exception->response->status() === 404) {
                $this->markUnavailable($approval);
            } else {
                $exception->handle('Error while reading an approval of a care plan');
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while reading an approval of a care plan');
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Approval of a care plan is not refreshed', __('care-plan.approval_result_unavailable'));
        }

        return null;
    }

    /**
     * Send the stored request for an approval. eHealth creates the approval at once or with a job.
     *
     * @param  EhealthLink  $link
     * @return void
     */
    protected function sendRequest(EhealthLink $link): void
    {
        $approval = $link->linkable;

        try {
            $response = EHealth::approval()->createApproval(
                $this->carePlan->person->uuid,
                objectMapper()->map($approval, EhealthCreateData::class)->toArray(),
            );
            $data = $response->validate();

            if ($response->getStatusCode() === 202) {
                RemoteEHealthLinksProcessing::track($link, $data);
                $this->follow($link);

                return;
            }

            $approval = Repository::approval()->saveCreated($link, $data);
            $link->refresh()->markAsProcessed($data->all());
        } catch (EHealthException|EHealthConnectionException $exception) {
            $link->markAsFailed();

            if ($this->isRejection($exception)) {
                Repository::approval()->markUnavailable($approval);
            }

            $exception->handle('Error while requesting an approval of a care plan');
            $this->notifyChanged();

            return;
        } catch (Throwable $exception) {
            $link->markAsFailed();
            $this->handleDatabaseErrors($exception, 'Created approval of a care plan is not stored', __('care-plan.submission_unconfirmed'));
            $this->notifyChanged();

            return;
        }

        if ($approval->grantsAccess()) {
            $this->finishRequest('care-plan.approval_created');
        } else {
            $this->openConfirmation($approval, $data);
        }
    }

    /**
     * Send the confirmation of the approval. An approval that is already confirmed is read from eHealth.
     *
     * @param  Approval  $approval
     * @param  array{code?: int}  $payload
     * @return void
     */
    protected function sendConfirmation(Approval $approval, array $payload): void
    {
        try {
            $response = EHealth::approval()->verify($this->carePlan->person->uuid, $approval->uuid, $payload);
            $data = $response->validate();

            if ($response->getStatusCode() === 202) {
                $link = Repository::approval()->startOperation($approval, ApprovalOperation::CONFIRMATION);
                RemoteEHealthLinksProcessing::track($link, $data);
                $this->showAuthModal = false;
                $this->follow($link);

                return;
            }

            if (($data['is_verified'] ?? true) === true) {
                Repository::approval()->markAsVerified($approval);
            }
        } catch (EHealthResponseException $exception) {
            if (ApprovalApi::isAlreadyVerified($exception)) {
                $this->refreshApproval($approval);
            } elseif ($exception->response->status() === 404) {
                $this->showAuthModal = false;
                $this->markUnavailable($approval);

                return;
            } else {
                $exception->handle('Error while confirming an approval of a care plan');
                $this->showCodeError(Session::get('error'));

                return;
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while confirming an approval of a care plan');
            $this->showCodeError(Session::get('error'));

            return;
        } catch (ValidationException) {
            $this->refreshApproval($approval);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Confirmed approval of a care plan is not stored', __('care-plan.approval_verified_refresh_pending'));

            return;
        }

        if ($approval->grantsAccess()) {
            $this->showAuthModal = false;
            $this->finishRequest('care-plan.approval_verified');
        } else {
            $this->showCodeError(__('care-plan.approval_verify_error'));
        }
    }

    /**
     * Send the request to send the code again.
     *
     * @param  Approval  $approval
     * @return void
     */
    protected function sendSmsAgain(Approval $approval): void
    {
        $link = null;

        try {
            $link = Repository::approval()->startOperation($approval, ApprovalOperation::RESEND_SMS);
            $response = EHealth::approval()->resendSms($this->carePlan->person->uuid, $approval->uuid);
            $data = $response->validate();

            if ($response->getStatusCode() === 202) {
                RemoteEHealthLinksProcessing::track($link, $data);
                $this->smsLinkId = $link->id;
                Session::flash('info', __('care-plan.sms_resend_processing'));

                return;
            }

            $link->markAsProcessed($data->all());
        } catch (EHealthException|EHealthConnectionException $exception) {
            $link->markAsFailed();

            if ($exception instanceof EHealthResponseException && ApprovalApi::isAlreadyVerified($exception)) {
                $this->refreshApproval($approval);

                if ($approval->grantsAccess()) {
                    $this->showAuthModal = false;
                    $this->finishRequest('care-plan.approval_verified');

                    return;
                }
            }

            $exception->handle('Error while sending the code of an approval again');
            $this->showCodeError(Session::get('error'));

            return;
        } catch (Throwable $exception) {
            $link?->markAsFailed();
            $this->handleDatabaseErrors($exception, 'Code of an approval is not sent again', __('care-plan.sms_resend_error'));
            $this->showSmsResult(false);

            return;
        }

        $this->showSmsResult(true);
    }

    /**
     * Send the cancellation of the approval. eHealth cancels it at once or with a job.
     *
     * @param  Approval  $approval
     * @return void
     * @throws ValidationException
     */
    protected function sendCancellation(Approval $approval): void
    {
        try {
            $response = EHealth::approval()->cancelApproval($this->carePlan->person->uuid, $approval->uuid);
            $data = $response->validate();

            if ($response->getStatusCode() === 202) {
                $link = Repository::approval()->startOperation($approval, ApprovalOperation::CANCEL);
                RemoteEHealthLinksProcessing::track($link, $data);
                $this->requestLinkId = $link->id;
                Session::flash('info', __('care-plan.approval_cancel_processing'));

                return;
            }
        } catch (EHealthResponseException $exception) {
            if ($exception->response->status() !== 404) {
                $this->isReplacing = false;
                $exception->handle('Error while cancelling an approval of a care plan');

                return;
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $this->isReplacing = false;
            $exception->handle('Error while cancelling an approval of a care plan');

            return;
        } catch (Throwable $exception) {
            $this->isReplacing = false;
            $this->handleDatabaseErrors($exception, 'Cancellation of an approval is not confirmed', __('care-plan.approval_cancel_unconfirmed'));

            return;
        }

        Repository::approval()->markCancelled($approval->uuid);
        $this->finishCancellation();
    }

    /**
     * Confirm the created approval of an inpatient care plan in the queue.
     *
     * @param  Approval  $approval
     * @return void
     */
    protected function confirmInpatientAccess(Approval $approval): void
    {
        try {
            $link = Repository::approval()->startOperation($approval, ApprovalOperation::INPATIENT_CONFIRMATION);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Confirmation of an inpatient approval is not stored');

            return;
        }

        $this->queueInpatientAccess($link);
    }

    /**
     * Queue the request for the access to an inpatient care plan.
     *
     * @param  EhealthLink  $link
     * @return void
     */
    protected function queueInpatientAccess(EhealthLink $link): void
    {
        try {
            RemoteEHealthLinksProcessing::follow(
                $link,
                legalEntity(),
                Auth::user(),
                Session::get(config('ehealth.api.oauth.bearer_token')),
            );
        } catch (Throwable $exception) {
            $link->markAsFailed();
            $this->handleDatabaseErrors($exception, 'Access to an inpatient care plan is not queued', __('care-plan.inpatient_access_failed'));
            $this->notifyChanged();

            return;
        }

        $this->follow($link, 'care-plan.inpatient_access_processing');
    }

    /**
     * Find the approval the user can cancel. The user is told when there is none.
     *
     * @param  string  $approvalUuid
     * @return Approval|null
     */
    protected function findCancellable(string $approvalUuid): ?Approval
    {
        $approval = Approval::openingCarePlan($this->carePlan)
            ->cancellableBy(Auth::user(), legalEntity())
            ->whereUuid($approvalUuid)
            ->first();

        if ($approval === null) {
            Session::flash('error', __('approval.messages.cancel_forbidden'));
        }

        return $approval;
    }

    /**
     * Open the modal for confirming the approval.
     *
     * @param  Approval  $approval
     * @param  ApprovalDetails  $details
     * @return void
     */
    protected function openConfirmation(Approval $approval, ApprovalDetails $details): void
    {
        $this->confirmationMethod = $this->resolveConfirmationMethod(
            $details['authentication_method_current'] ?? ($details['urgent']['authentication_method_current'] ?? []),
            $approval->authorizeWith,
        );

        if (AuthenticationMethod::confirmationMethod($this->confirmationMethod) === null) {
            Session::flash('error', __('care-plan.approval_result_unavailable'));

            return;
        }

        $this->approvalUuid = $approval->uuid;
        $this->form->reset(['verificationCode', 'offlineAcknowledged']);
        $this->resetValidation();
        $this->smsResent = $approval->isSmsResent();
        $this->showAuthModal = true;
        $this->notifyChanged();
    }

    /**
     * Find out how the approval is confirmed: eHealth does not tell the method of a representative.
     *
     * @param  array  $method  Current method of the approval
     * @param  string|null  $authMethodUuid  Method the approval was requested with
     * @return array
     */
    protected function resolveConfirmationMethod(array $method, ?string $authMethodUuid): array
    {
        if (AuthenticationMethod::confirmationMethod($method) !== null) {
            return $method;
        }

        if (!empty($method['number'])) {
            return [...$method, 'reference' => ['type' => AuthenticationMethod::OTP->value, 'phone_number' => $method['number']]];
        }

        $this->loadAuthMethods();
        $selected = array_find($this->authMethods, static fn(array $candidate): bool => $candidate['uuid'] === $authMethodUuid);

        if ($selected === null || AuthenticationMethod::confirmationMethod($selected) !== null) {
            return $selected ?? $method;
        }

        try {
            $methods = EHealth::person()->getAuthMethods($selected['value'])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while loading authentication methods of a representative');

            return $method;
        } catch (ValidationException) {
            return $method;
        }

        $types = array_column($methods, null, 'type');
        $reference = $types[AuthenticationMethod::OTP->value] ?? ($types[AuthenticationMethod::OFFLINE->value] ?? null);

        return $reference === null
            ? $method
            : [
                'type' => AuthenticationMethod::THIRD_PERSON->value,
                'reference' => ['type' => $reference['type'], 'phone_number' => $reference['phone_number'] ?? null],
            ];
    }

    /**
     * Follow the request until eHealth processes it.
     *
     * @param  EhealthLink  $link
     * @param  string  $message  Lang key
     * @return void
     */
    protected function follow(EhealthLink $link, string $message = 'care-plan.approval_access_processing'): void
    {
        $this->requestLinkId = $link->id;
        Session::flash('info', __($message));
        $this->notifyChanged();
    }

    /**
     * Tell the user that the access is granted.
     *
     * @param  string  $message  Lang key
     * @return void
     */
    protected function finishRequest(string $message): void
    {
        Session::flash('success', __($message));
        $this->notifyChanged();
    }

    /**
     * Tell the user that the approval is cancelled or request the new one it is replaced with.
     *
     * @return void
     * @throws ValidationException
     */
    protected function finishCancellation(): void
    {
        $this->notifyChanged();

        if ($this->isReplacing) {
            $this->isReplacing = false;
            $this->createApproval();
        } else {
            Session::flash('success', __('care-plan.approval_cancelled'));
        }
    }

    /**
     * Store that eHealth does not have the approval any more.
     *
     * @param  Approval  $approval
     * @return void
     */
    protected function markUnavailable(Approval $approval): void
    {
        Repository::approval()->markUnavailable($approval);
        Session::flash('error', __('care-plan.approval_expired_404'));
        $this->notifyChanged();
    }

    /**
     * Show whether the code has been sent again.
     *
     * @param  bool  $isSent
     * @return void
     */
    protected function showSmsResult(bool $isSent): void
    {
        $this->smsResent = $isSent;
        $this->form->reset('verificationCode');
        $this->resetValidation();

        if ($isSent) {
            Session::flash('success', __('care-plan.sms_resent'));
        } else {
            $this->showCodeError(__('care-plan.sms_resend_error'));
        }
    }

    /**
     * Show the error in the modal, which stays open, and in the page message.
     *
     * @param  string  $message
     * @return void
     */
    protected function showCodeError(string $message): void
    {
        $this->addError('form.verificationCode', $message);
        Session::flash('error', $message);
    }

    /**
     * Tell the user why eHealth rejected the followed request.
     *
     * @param  EhealthLink  $link
     * @return void
     */
    protected function flashRejected(EhealthLink $link): void
    {
        $operation = $link->approvalOperation();

        Session::flash('error', match (true) {
            $link->error !== null => new EHealthValidationException(['error' => $link->error])->getFormattedMessage(),
            $operation === ApprovalOperation::CANCEL => __('care-plan.approval_cancel_error'),
            $operation?->isInpatient() === true => __('care-plan.inpatient_access_failed'),
            default => __('care-plan.approval_create_error'),
        });
        $this->notifyChanged();
    }

    /**
     * Tell the user why approvals of the care plan can not be requested or confirmed.
     *
     * @return void
     */
    protected function flashUnavailable(): void
    {
        Session::flash('error', $this->isReadOnly
            ? __('care-plan.cannot_grant_terminal', ['status' => CarePlanStatus::labelFor($this->carePlan->status)])
            : __('care-plan.approval_access_denied'));
    }

    /**
     * Whether eHealth has refused the request, unlike a failure after which its outcome is not known.
     *
     * @param  EHealthException|EHealthConnectionException  $exception
     * @return bool
     */
    protected function isRejection(EHealthException|EHealthConnectionException $exception): bool
    {
        return $exception instanceof EHealthValidationException
            || ($exception instanceof EHealthResponseException && $exception->getCode() < 500 && $exception->getCode() !== 408);
    }

    /**
     * Reload the approvals and let the page of the care plan refresh what they open.
     *
     * @return void
     */
    protected function notifyChanged(): void
    {
        $this->refreshApprovals();
        $this->dispatch('care-plan-approvals-changed');
    }
}
