<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Classes\eHealth\EHealth;
use App\Dto\CarePlan\Ehealth as EhealthData;
use App\Dto\CarePlan\Model as CarePlanData;
use App\Enums\CarePlanStatus;
use App\Enums\CarePlanTermsOfService;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\CarePlan\Forms\CarePlanForm as Form;
use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\CarePlan;
use App\Models\Declaration;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Form of a care plan based on an encounter of the patient, shared by the pages creating the care plan and editing its draft.
 */
abstract class BaseCarePlanComponent extends BasePatientComponent
{
    public Form $form;

    /**
     * Local ID of the encounter the care plan is based on.
     *
     * @var int
     */
    #[Locked]
    public int $encounterId;

    /**
     * UUID of the episode the encounter belongs to.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $encounterEpisodeUuid = null;

    /**
     * Local ID of the employee who authors the care plan, null when the user has no such employee.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $authorId = null;

    /**
     * Type of the medical record selected in the supporting info picker.
     *
     * @var string
     */
    public string $medicalRecordType = 'CONDITION';

    /**
     * Whether the signature modal is open.
     *
     * @var bool
     */
    public bool $showSignatureModal = false;

    protected array $dictionaryNames = ['eHealth/care_plan_categories', 'eHealth/encounter_classes', 'POSITION'];

    /**
     * Care plan the form is stored to.
     *
     * @return CarePlan
     */
    abstract protected function carePlan(): CarePlan;

    /**
     * Whether the user has access to all the data of the patient, not only to the records of the current legal entity.
     *
     * @return bool
     */
    #[Computed]
    public function hasPatientAccess(): bool
    {
        return Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            || Approval::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists();
    }

    /**
     * Employees of the current legal entity that can be picked as co-authors.
     *
     * @return list<array{uuid: string, name: string}>
     */
    #[Computed]
    public function doctors(): array
    {
        return Employee::carePlanContributors(legalEntity()->id)
            ->get()
            ->map(fn(Employee $employee): array => [
                'uuid' => $employee->uuid,
                'name' => $employee->fullName . ' - ' . ($this->dictionaries['POSITION'][$employee->position] ?? ''),
            ])
            ->all();
    }

    /**
     * Episodes of the patient that can be attached as supporting info.
     *
     * @return list<array{uuid: string, name: string, date: string}>
     */
    #[Computed]
    public function availableEpisodes(): array
    {
        return Episode::readableFor($this->patient(), $this->hasPatientAccess)
            ->attachableToCarePlan($this->encounterEpisodeUuid)
            ->get()
            ->map(fn(Episode $episode): array => [
                'uuid' => $episode->uuid,
                'name' => $episode->name,
                'date' => $this->formatDate($episode->period?->start),
            ])
            ->all();
    }

    /**
     * Diagnoses of the encounter.
     *
     * @return list<array{date: string, name: string}>
     */
    #[Computed]
    public function diagnoses(): array
    {
        return Condition::readableFor($this->patient(), $this->hasPatientAccess)
            ->diagnosedInEncounter($this->encounterId)
            ->get()
            ->map(fn(Condition $condition): array => [
                'date' => $this->formatDate($condition->assertedDate),
                'name' => ($condition->code?->text ?: $condition->code?->coding->first()?->code) ?? '-',
            ])
            ->all();
    }

    /**
     * Validate and sign the form, store the care plan as a draft and submit it to eHealth.
     * The content is signed before the care plan is stored, so a wrong key or password leaves no record behind.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $validated = $this->validateForm([...$this->rulesForStoring(), ...$this->form->signingRules()]);

        if ($validated === null) {
            $this->showSignatureModal = $this->getErrorBag()->hasAny(['form.knedp', 'form.keyContainer', 'form.password']);

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                objectMapper()->map($this->form, EhealthData::class)->toArray(),
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing care plan');

            return;
        }

        $this->showSignatureModal = false;

        try {
            $carePlan = $this->storeCarePlan();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store care plan draft');

            return;
        }

        $this->submitToEHealth($carePlan, $signedContent);
    }

    /**
     * Fill the fields taken from the patient, the legal entity and the encounter, which the user does not change.
     *
     * @param  Encounter  $encounter
     * @return void
     */
    protected function fillFromEncounter(Encounter $encounter): void
    {
        $this->encounterId = $encounter->id;
        $this->encounterEpisodeUuid = $encounter->episode?->value;

        $this->form->patient = $this->patientFullName;
        $this->form->patientUuid = $this->uuid;
        $this->form->legalEntityUuid = legalEntity()->uuid;
        $this->form->encounter = $encounter->uuid;
        $this->form->medical_number = (string) $encounter->id;
        $this->form->termsOfService = (CarePlanTermsOfService::tryFrom((string) $encounter->class?->code)
            ?? CarePlanTermsOfService::OUTPATIENT)->value;

        $this->form->fillAddresses($this->primaryDiagnoses($encounter));

        $this->loadAuthor();
    }

    /**
     * Primary diagnosis of the encounter as codeable concepts. The diagnosis of an encounter of a merged preperson
     * has to belong to the same preperson.
     *
     * @param  Encounter  $encounter
     * @return list<array{coding: list<array{system: string, code: string}>, text?: string}>
     */
    protected function primaryDiagnoses(Encounter $encounter): array
    {
        return MedicalEventsRepository::encounter()->primaryDiagnosisConditions($encounter)
            ->filter(static fn(Condition $condition): bool => $condition->code !== null
                && (int) $condition->prepersonId === (int) $encounter->getAttribute('preperson_id'))
            ->map(static fn(Condition $condition): array => array_filter([
                'coding' => $condition->code->coding
                    ->sortBy('id')
                    ->map(static fn(Coding $coding): array => $coding->only(['system', 'code']))
                    ->values()
                    ->all(),
                'text' => $condition->code->text,
            ]))
            ->values()
            ->all();
    }

    /**
     * Set the employee of the user who provides care on the terms of service of the encounter as the author.
     *
     * @return void
     */
    protected function loadAuthor(): void
    {
        $author = Auth::user()->getCarePlanWriterEmployee($this->form->termsOfService);

        if ($author === null) {
            return;
        }

        $this->authorId = $author->id;
        $this->form->authorUuid = $author->uuid;
        $this->form->author = $author->fullName;
    }

    /**
     * Rules the form has to meet to be stored, either as a draft or before it is submitted.
     *
     * @return array
     */
    protected function rulesForStoring(): array
    {
        return $this->form->rulesForCreate(array_column($this->availableEpisodes, 'uuid'));
    }

    /**
     * Validate the form against the given rules, flashing the first error;
     * returns `null` when the data is invalid.
     *
     * @param  array  $rules
     * @return array|null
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
     * Store the care plan mapped from the form as a draft.
     *
     * @return CarePlan
     * @throws Throwable
     */
    protected function storeCarePlan(): CarePlan
    {
        return Repository::carePlan()->save(
            objectMapper()->map($this->form, CarePlanData::class),
            $this->carePlan()->fill(['author_id' => $this->authorId]),
        );
    }

    /**
     * Submit the stored draft to eHealth with its signed content. eHealth either creates the care plan at once
     * or processes it with a job, which is followed until it is finished.
     *
     * @param  CarePlan  $carePlan
     * @param  string  $signedContent
     * @return void
     */
    protected function submitToEHealth(CarePlan $carePlan, string $signedContent): void
    {
        try {
            $submission = Repository::carePlan()->beginSubmission($carePlan, ['status' => CarePlanStatus::PENDING->value]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while starting care plan submission');
            $this->redirectToCarePlan($carePlan->id);

            return;
        }

        if ($submission === null) {
            Session::flash('error', __('care-plan.submission_pending'));
            $this->redirectToCarePlan($carePlan->id);

            return;
        }

        try {
            $response = EHealth::carePlan()->create($this->uuid, [
                'signed_data' => $signedContent,
                'signed_data_encoding' => 'base64',
            ]);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while creating care plan');
            $submission->markAsFailed();
            $this->redirectToCarePlan($carePlan->id);

            return;
        }

        try {
            $responseData = $response->validate();

            if ($response->getStatusCode() === Response::HTTP_CREATED) {
                RemoteEHealthLinksProcessing::finishSubmission(
                    $submission,
                    ['status' => JobStatus::PROCESSED->value, 'response_data' => $responseData],
                    Auth::user(),
                    legalEntity(),
                    Session::get(config('ehealth.api.oauth.bearer_token')),
                );

                Session::flash('success', __('care-plan.submission_confirmed'));
            } else {
                RemoteEHealthLinksProcessing::track($submission, $responseData);

                Session::flash('success', __('care-plan.submission_pending'));
            }
        } catch (Throwable $exception) {
            Log::channel('e_health_errors')->error('Submitted care plan is not tracked', [
                'carePlanId' => $carePlan->id,
                'statusCode' => $response->getStatusCode(),
                'exception' => $exception->getMessage(),
            ]);
            Session::flash('error', __('errors.ehealth.messages.submission_not_tracked'));
        }

        $this->redirectToCarePlan($carePlan->id);
    }

    /**
     * Open the view page of the stored care plan.
     *
     * @param  int  $carePlanId
     * @return void
     */
    protected function redirectToCarePlan(int $carePlanId): void
    {
        $this->redirectRoute('care-plans.show', [legalEntity(), $carePlanId], navigate: true);
    }

    /**
     * Date of the stored moment in the format shown on the page, a dash when there is none.
     *
     * @param  string|null  $moment
     * @return string
     */
    protected function formatDate(?string $moment): string
    {
        return $moment ? CarbonImmutable::parse($moment)->format(config('app.date_format')) : '-';
    }
}
