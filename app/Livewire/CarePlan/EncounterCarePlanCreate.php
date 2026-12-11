<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Classes\eHealth\EHealth;
use App\Dto\CarePlan\Ehealth as CarePlanEhealth;
use App\Dto\CarePlan\Model as CarePlanData;
use App\Enums\CarePlanStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\CarePlan\Forms\CarePlanForm;
use App\Models\CarePlan;
use App\Models\Declaration;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Creates a care plan based on a finished encounter of the patient.
 * The route checks access with CarePlanPolicy::create(), CarePlanForm validates the fields,
 * the DTOs map the form and the repository stores the care plan.
 */
class EncounterCarePlanCreate extends Component
{
    use FormTrait;

    /**
     * Fields of the care plan.
     *
     * @var CarePlanForm
     */
    public CarePlanForm $form;

    /**
     * Local ID of the patient.
     *
     * @var int
     */
    #[Locked]
    public int $personId;

    /**
     * eHealth UUID of the patient, shown by the patient layout.
     *
     * @var string
     */
    #[Locked]
    public string $uuid;

    /**
     * Full name of the patient, shown by the patient layout.
     *
     * @var string
     */
    #[Locked]
    public string $patientFullName;

    /**
     * Local ID of the encounter the care plan is based on.
     *
     * @var int
     */
    #[Locked]
    public int $encounterId;

    /**
     * Local ID of the employee who authors the care plan, null when the user has no employee for the terms of service.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $authorId = null;

    /**
     * Category codes allowed for the diagnoses of the encounter.
     *
     * @var list<string>
     */
    #[Locked]
    public array $allowedCategoryCodes = [];

    /**
     * Doctors and specialists of the legal entity who may be co-authors.
     *
     * @var list<array{uuid: string, name: string}>
     */
    #[Locked]
    public array $doctors = [];

    /**
     * Episodes which may be attached as supporting info.
     *
     * @var list<array{uuid: string, name: string, date: string}>
     */
    #[Locked]
    public array $availableEpisodes = [];

    /**
     * Diagnoses of the encounter, shown read-only.
     *
     * @var list<array{date: string, name: string}>
     */
    #[Locked]
    public array $diagnoses = [];

    /**
     * Kind of the medical record selected in the supporting info picker.
     *
     * @var string
     */
    public string $medicalRecordType = 'CONDITION';

    /**
     * Whether the KEP signature modal is open.
     *
     * @var bool
     */
    public bool $showSignatureModal = false;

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
     * Fill the form from the encounter: the fields the user cannot change and the options the form validates against.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person  $person
     * @param  Encounter  $encounter
     * @return void
     */
    public function mount(LegalEntity $legalEntity, Person $person, Encounter $encounter): void
    {
        $user = Auth::user();
        $encounter->loadMissing(['period', 'episode', 'class']);

        $this->personId = $person->id;
        $this->uuid = $person->uuid;
        $this->patientFullName = $person->fullName;
        $this->encounterId = $encounter->id;

        $this->form->uuid = Str::uuid()->toString();
        $this->form->patient = $person->fullName;
        $this->form->patientUuid = $person->uuid;
        $this->form->legalEntityUuid = $legalEntity->uuid;
        $this->form->encounter = $encounter->uuid;
        $this->form->medical_number = (string) $encounter->id;
        $this->form->termsOfService = $encounter->class?->code === 'INPATIENT' ? 'INPATIENT' : 'OUTPATIENT';
        $this->form->title = __('care-plan.default_title', [
            'date' => Carbon::parse($encounter->period?->start ?? now())->format('d.m.Y'),
        ]);
        $this->form->periodStart = now()->format(config('app.date_format'));
        $this->form->periodStartTime = now()->format('H:i');

        $this->form->addresses = MedicalEventsRepository::encounter()->primaryDiagnosisConditions($encounter)
            ->map(static fn (Condition $condition): ?array => MedicalEventsRepository::codeableConcept()->toResource($condition->code))
            ->filter()
            ->values()
            ->all();
        $this->allowedCategoryCodes = $this->form->categoryCodes();
        $this->form->category = count($this->allowedCategoryCodes) === 1 ? $this->allowedCategoryCodes[0] : '';

        $author = $user->getCarePlanWriterEmployee($this->form->termsOfService);
        $this->authorId = $author?->id;
        $this->form->authorUuid = (string) $author?->uuid;
        $this->form->author = (string) $author?->party?->fullName;

        $this->doctors = Employee::carePlanContributors($legalEntity->id)
            ->get()
            ->map(static fn (Employee $employee): array => [
                'uuid' => $employee->uuid,
                'name' => $employee->party->fullName.' ('.($employee->position ?? '').')',
            ])
            ->all();
        $this->form->allowedCoAuthors = array_column($this->doctors, 'uuid');

        $hasPatientAccess = Declaration::accessGrantedTo($user, $person, $legalEntity)->exists()
            || Approval::accessGrantedTo($user, $person, $legalEntity)->exists();

        $this->availableEpisodes = Episode::readableFor($person, $hasPatientAccess)
            ->attachableToCarePlan($encounter->episode?->value)
            ->get()
            ->map(static fn (Episode $episode): array => [
                'uuid' => $episode->uuid,
                'name' => $episode->name,
                'date' => $episode->period?->start ? Carbon::parse($episode->period->start)->format('d.m.Y') : '',
            ])
            ->values()
            ->all();
        $this->form->allowedEpisodes = array_column($this->availableEpisodes, 'uuid');
        $this->form->episodes = array_values(array_filter(
            $this->availableEpisodes,
            static fn (array $episode): bool => $episode['uuid'] === $encounter->episode?->value
        ));

        $this->diagnoses = Condition::readableFor($person, $hasPatientAccess)
            ->diagnosedInEncounter($encounter->id)
            ->get()
            ->map(static fn (Condition $condition): array => [
                'date' => $condition->assertedDate ? Carbon::parse($condition->assertedDate)->format('d.m.Y') : '-',
                'name' => ($condition->code?->text ?: null) ?? ($condition->code?->coding?->first()?->code ?: null) ?? '-',
            ])
            ->values()
            ->all();

        $this->getDictionary();
    }

    /**
     * Validate the form and store the care plan locally with the draft status, to be signed later.
     *
     * @return void
     */
    public function save(): void
    {
        try {
            $this->form->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $carePlan = $this->storeCarePlan();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store care plan');

            return;
        }

        Session::flash('success', __('care-plan.draft_saved'));
        $this->redirectRoute('care-plans.edit', [legalEntity(), $carePlan->id], navigate: true);
    }

    /**
     * Sign the care plan with KEP, store it locally and send it to eHealth.
     * The payload is signed before anything is stored, so a wrong key or password leaves no record behind.
     * Once stored, the page always moves to the care plan, whose page shows whether eHealth confirmed it.
     *
     * @param  string  $keyContainer  Key container in base64, passed by the signature modal
     * @param  string  $password  Password of the key container
     * @return void
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        try {
            $validated = $this->form->validate($this->form->rulesForSigning());
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());
            $this->showSignatureModal = $exception->validator->errors()->hasAny(['form.knedp', 'form.keyContainer', 'form.password']);

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                objectMapper()->map($this->form, CarePlanEhealth::class)->toArray(),
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error while signing care plan');

            return;
        }

        $this->showSignatureModal = false;

        try {
            $carePlan = $this->storeCarePlan();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store care plan');

            return;
        }

        try {
            $submission = Repository::carePlan()->beginSubmission($carePlan, ['status' => CarePlanStatus::PENDING->value]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while starting care plan submission');
            $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan->id], navigate: true);

            return;
        }

        try {
            $response = EHealth::carePlan()->create($this->form->patientUuid, [
                'signed_data' => $signedContent,
                'signed_data_encoding' => 'base64'
            ]);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while creating care plan');
            $submission->markAsFailed();
            $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan->id], navigate: true);

            return;
        }

        try {
            $result = $response->validate();

            if ($response->getStatusCode() !== 201) {
                RemoteEHealthLinksProcessing::track($submission, $result);
                Session::flash('info', __('care-plan.submission_pending'));
            } else {
                RemoteEHealthLinksProcessing::finishSubmission(
                    $submission,
                    ['status' => 'processed', 'response_data' => $result],
                    Auth::user(),
                    legalEntity(),
                    Session::get(config('ehealth.api.oauth.bearer_token'))
                );
                Session::flash('success', __('care-plan.submission_confirmed'));
            }
        } catch (Throwable $exception) {
            Log::channel('e_health_errors')->error('Submitted care plan is not tracked', [
                'carePlanId' => $carePlan->id,
                'statusCode' => $response->getStatusCode(),
                'exception' => $exception->getMessage()
            ]);
            Session::flash('error', __('errors.ehealth.messages.submission_not_tracked'));
        }

        $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan->id], navigate: true);
    }

    /**
     * Store the care plan mapped from the form with the draft status, for the patient's encounter.
     *
     * @return CarePlan
     * @throws Throwable
     */
    protected function storeCarePlan(): CarePlan
    {
        return Repository::carePlan()->save(
            objectMapper()->map($this->form, CarePlanData::class),
            new CarePlan([
                'uuid' => $this->form->uuid,
                'person_id' => $this->personId,
                'legal_entity_id' => legalEntity()->id,
                'author_id' => $this->authorId,
                'encounter_id' => $this->encounterId,
            ])
        );
    }

    /**
     * Render the care plan form.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.encounter-care-plan-create', [
            'categories' => $this->dictionaries['eHealth/care_plan_categories'] ?? [],
        ]);
    }
}
