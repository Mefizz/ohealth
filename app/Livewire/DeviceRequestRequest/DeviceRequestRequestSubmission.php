<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequestRequest;

use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\DeviceRequest\DraftForm as DraftFormData;
use App\Dto\DeviceRequest\Ehealth as EhealthData;
use App\Enums\Person\DeviceRequestStatus;
use App\Enums\ProgramQualificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\DeviceRequestRequest\Forms\DeviceRequestDraftForm;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Repositories\MedicalEvents\Repository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Traits\LogsExceptions;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Signs the stored drafts of device requests of a patient issued by the current legal entity, submits them to eHealth
 * and stores the device requests as eHealth keeps them. The pages with the drafts open it by events and reload
 * the drafts once a device request is changed.
 */
class DeviceRequestRequestSubmission extends Component
{
    use LogsExceptions;

    public DeviceRequestDraftForm $form;

    /**
     * Local ID of the patient.
     *
     * @var int
     */
    #[Locked]
    public int $personId;

    public bool $showSignatureModal = false;

    /**
     * Events of the pages with the device requests.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'sign-device-request-request' => 'openSigning',
        'prequalify-device-request-request' => 'prequalify',
        'sync-device-request-request' => 'sync',
    ];

    /**
     * Set the patient whose device requests are signed.
     *
     * @param  int  $personId
     * @return void
     */
    public function mount(int $personId): void
    {
        $this->personId = $personId;
    }

    /**
     * Check the draft with eHealth and open the signature modal.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openSigning(string $uuid): void
    {
        $this->showSignatureModal = $this->isReadyForSigning($uuid);
    }

    /**
     * Check the draft with eHealth and tell the user that it can be issued.
     *
     * @param  string  $uuid
     * @return void
     */
    public function prequalify(string $uuid): void
    {
        $this->showSignatureModal = false;

        if ($this->isReadyForSigning($uuid)) {
            Session::flash('success', __('device-requests.prequalify_passed'));
        }
    }

    /**
     * Sign the draft as it is stored and submit it to eHealth.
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
        $deviceRequest = $this->findDraft($this->form->uuid);

        if ($deviceRequest === null) {
            $this->showSignatureModal = false;
            Session::flash('error', __('device-requests.draft_not_editable'));

            return;
        }

        $this->fillForm($deviceRequest);

        if (!$this->isSubmittable()) {
            $this->showSignatureModal = false;

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                objectMapper()->map($this->form, EhealthData::class)->toArray(),
                $signingData['knedp'],
                $signingData['keyContainer'],
                $signingData['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing device request');

            return;
        }

        $this->showSignatureModal = false;
        $this->submit($deviceRequest, $signedContent);
    }

    /**
     * Store the device request as eHealth keeps it, which also finishes the submission eHealth has processed.
     *
     * @param  string  $uuid
     * @return void
     */
    public function sync(string $uuid): void
    {
        $deviceRequest = $this->issuedDeviceRequests()->whereUuid($uuid)->with('person')->first();

        if ($deviceRequest === null) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $synced = $this->syncFromEHealth($deviceRequest);

        if ($synced !== null) {
            $this->startRelatedActivity($synced);
            Session::flash('success', $deviceRequest->status === DeviceRequestStatus::DRAFT->value
                ? $synced->creationMessage()
                : __('device-requests.synced', ['status' => DeviceRequestStatus::labelFor($synced->status)]));
        }

        $this->dispatch('device-request-updated');
    }

    /**
     * Render the signature modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.device-request-request.device-request-request-submission');
    }

    /**
     * Device requests of the patient issued by the current legal entity.
     *
     * @return Builder<DeviceRequestRequest>
     */
    protected function issuedDeviceRequests(): Builder
    {
        return DeviceRequestRequest::forPerson($this->personId)->issuedByLegalEntity(legalEntity());
    }

    /**
     * Draft of the patient that can still be signed, null when there is no such draft.
     *
     * @param  string  $uuid
     * @return DeviceRequestRequest|null
     */
    protected function findDraft(string $uuid): ?DeviceRequestRequest
    {
        $deviceRequest = $this->issuedDeviceRequests()
            ->whereUuid($uuid)
            ->with(['person', 'employee.legalEntity'])
            ->first();

        return $deviceRequest?->isEditableRequest() ? $deviceRequest : null;
    }

    /**
     * Fill the form with the stored draft, keeping the selected signature provider.
     *
     * @param  DeviceRequestRequest  $deviceRequest
     * @return void
     */
    protected function fillForm(DeviceRequestRequest $deviceRequest): void
    {
        $this->form->fill(objectMapper()->map($deviceRequest, DraftFormData::class));
    }

    /**
     * Whether the draft is complete and eHealth allows to issue it, flashing the reason when it is not.
     *
     * @param  string  $uuid
     * @return bool
     */
    protected function isReadyForSigning(string $uuid): bool
    {
        $deviceRequest = $this->findDraft($uuid);

        if ($deviceRequest === null) {
            Session::flash('error', __('device-requests.draft_not_editable'));

            return false;
        }

        $this->fillForm($deviceRequest);
        $isReady = $this->isSubmittable() && $this->isQualified();

        if ($isReady) {
            $this->resetValidation();
        }

        return $isReady;
    }

    /**
     * Validate the stored draft, flashing the first error; the user corrects it on the page of the draft.
     *
     * @return bool
     */
    protected function isSubmittable(): bool
    {
        try {
            $this->form->validateWithPeriod($this->form->rulesForSubmission());
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            return false;
        }

        return true;
    }

    /**
     * Check with eHealth that the medical program covers the device request. Without a program there is nothing to check.
     * The settings of a program that rejects the device request are requested anew, since the stored ones allowed it.
     *
     * @return bool
     */
    protected function isQualified(): bool
    {
        if ($this->form->programId === '') {
            return true;
        }

        $payload = objectMapper()->map($this->form, EhealthData::class)->toArray();

        try {
            $programs = EHealth::deviceRequest()->prequalify($this->form->patientUuid, [
                'device_request' => Arr::except($payload, ['id', 'status', 'program']),
                'programs' => [$payload['program']],
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while prequalifying a device request');

            return false;
        } catch (ValidationException $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Prequalification of a device request is not valid',
                __('referrals.messages.operation_failed'),
            );

            return false;
        }

        $rejectedProgram = $programs->first(
            static fn(ProgramQualificationDetails $details): bool
                => $details->get('status') === ProgramQualificationStatus::INVALID->value,
        );

        if ($rejectedProgram !== null) {
            Cache::forget(MedicalProgramDictionary::KEY . ':fresh');
            Session::flash('error', $rejectedProgram->get('rejection_reason') ?? __('device-requests.prequalify_failed'));
        }

        return $rejectedProgram === null;
    }

    /**
     * Submit the signed draft and tell the user the result. eHealth processes it with a job, which is followed until it
     * is finished. A device request eHealth already has is stored as eHealth keeps it.
     *
     * @param  DeviceRequestRequest  $deviceRequest
     * @param  string  $signedContent
     * @return void
     */
    protected function submit(DeviceRequestRequest $deviceRequest, string $signedContent): void
    {
        try {
            $response = RemoteEHealthLinksProcessing::submitOperation(
                $deviceRequest,
                ['status' => DeviceRequestStatus::ACTIVE->value],
                fn(): EHealthResponse => EHealth::deviceRequest()->createSigned($this->form->patientUuid, [
                    'signed_data' => $signedContent,
                    'signed_data_encoding' => 'base64',
                ]),
            );
        } catch (EHealthValidationException $exception) {
            if ($exception->isDuplicateReferralError()) {
                $this->sync($deviceRequest->uuid);
            } else {
                $exception->handle('Error while creating a device request');
            }

            return;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while creating a device request');
            $this->dispatch('device-request-updated');

            return;
        } catch (ValidationException $exception) {
            Session::flash('warning', $exception->validator->errors()->first());

            return;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Submitted device request is not stored', __('referrals.messages.operation_failed'));

            return;
        }

        if ($response === null) {
            Session::flash('info', __('device-requests.submission_pending'));
            $this->dispatch('device-request-updated');
        } else {
            $this->sync($deviceRequest->uuid);
        }
    }

    /**
     * Mark the care plan activity the device request is based on as in progress.
     *
     * @param  DeviceRequestRequest  $deviceRequest
     * @return void
     */
    protected function startRelatedActivity(DeviceRequestRequest $deviceRequest): void
    {
        if ($deviceRequest->status === DeviceRequestStatus::ACTIVE->value) {
            $deviceRequest->carePlanActivity(legalEntity()->id)?->markInProgress();
        }
    }

    /**
     * Store the device request as eHealth keeps it, null when eHealth does not return it.
     *
     * @param  DeviceRequestRequest  $deviceRequest
     * @return DeviceRequestRequest|null
     */
    protected function syncFromEHealth(DeviceRequestRequest $deviceRequest): ?DeviceRequestRequest
    {
        try {
            $details = EHealth::deviceRequest()->getById($deviceRequest->person->uuid, $deviceRequest->uuid)->validate();

            return Repository::deviceRequest()->sync($details, $deviceRequest->person);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting a device request', __('device-requests.submission_refresh_failed'));
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Device request returned by eHealth is not stored',
                __('device-requests.submission_refresh_failed'),
            );
        }

        return null;
    }
}
