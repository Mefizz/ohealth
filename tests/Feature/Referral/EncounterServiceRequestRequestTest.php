<?php

declare(strict_types=1);

namespace Tests\Feature\Referral;

use App\Classes\eHealth\Api\Division as DivisionApi;
use App\Classes\eHealth\Api\Patient\ServiceRequest as ServiceRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\DivisionSearch;
use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Middleware\CheckSessionToken;
use App\Contracts\SignatureProvider;
use App\Enums\Person\EncounterStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Enums\ProgramQualificationStatus;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Http\Middleware\EnsureSingleSession;
use App\Livewire\ServiceRequestRequest\EncounterServiceRequestRequestCreate;
use App\Livewire\ServiceRequestRequest\EncounterServiceRequestRequestEdit;
use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestDraftForm;
use App\Livewire\ServiceRequestRequest\ServiceRequestRequestSubmission;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\EncounterHospitalization;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Policies\EncounterPolicy;
use App\Repositories\MedicalEvents\Repository;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\Dictionaries\ServiceDictionary;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsServiceRequestResponses;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\Feature\Composition\UsesCompositionDictionaries;
use Tests\TestCase;

class EncounterServiceRequestRequestTest extends TestCase
{
    use BuildsServiceRequestResponses;
    use CompositionTestFixtures;
    use DatabaseTransactions;
    use UsesCompositionDictionaries;

    protected LegalEntity $legalEntity;

    protected Person $person;

    protected Encounter $encounter;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00+02:00'));
        $this->fakeSignatureService();

        foreach ([MedicalProgramDictionary::KEY, ServiceDictionary::KEY] as $key) {
            $this->cacheDictionary($key, []);
        }

        Cache::forever(BasicDictionary::KEY, [...Cache::get(BasicDictionary::KEY, []), [
            'name' => 'SERVICE_REQUEST_PRIORITY',
            'values' => [
                ['code' => 'routine', 'description' => 'Планове', 'is_active' => true],
                ['code' => 'urgent', 'description' => 'Ургентне', 'is_active' => true],
                ['code' => 'retired', 'description' => 'Неактивний пріоритет', 'is_active' => false],
            ],
        ], [
            'name' => 'SPECIALITY_TYPE',
            'values' => [['code' => 'THERAPIST', 'description' => 'Терапія', 'is_active' => true]],
        ]]);

        $this->partialMock(EncounterPolicy::class)->shouldReceive('view')->andReturn(Response::allow());

        $fixture = $this->compositionFixture(scopes: ['encounter:read', 'service_request:write']);
        $this->legalEntity = $fixture['legalEntity'];
        $this->person = $fixture['person'];
        $this->encounter = $this->createEncounter($this->person);
        $fixture['user']->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($fixture['user'], 'ehealth');
        $this->withSession(['ehealth_legal_entity_uuid' => $this->legalEntity->uuid]);
        $this->withoutMiddleware([EnsureSingleSession::class, CheckSessionToken::class]);
        $this->fakeEHealth(['*' => Http::response($this->eHealthBody([]))]);
    }

    public function test_saved_draft_opens_its_page_with_the_same_values(): void
    {
        $programId = (string) Str::uuid();
        $this->cacheDictionary(MedicalProgramDictionary::KEY, [[
            'id' => $programId, 'name' => 'Програма державних фінансових гарантій', 'type' => 'SERVICE', 'is_active' => true,
        ]]);

        $component = $this->createPage()
            ->assertSet('form.programId', $programId)
            ->assertSet('form.startTime', '12:30')
            ->set('form.serviceId', (string) Str::uuid())
            ->set('form.programId', '')
            ->set('form.quantity', 2.5)
            ->set('form.note', 'Збережено до підписання')
            ->call('save')
            ->assertHasNoErrors();

        $draft = $this->draft();
        $component->assertRedirect($this->editUrl($draft));

        $this->editPage($draft)
            ->assertSet('form.uuid', $draft->uuid)
            ->assertSet('form.programId', '')
            ->assertSet('form.quantity', 2.5)
            ->assertSet('form.startedAt', '05.11.2026')
            ->assertSet('form.startTime', '12:30')
            ->assertSet('form.note', 'Збережено до підписання')
            ->assertSet('isSigningRequested', false)
            ->assertSet('isReadonly', false)
            ->set('form.note', 'Змінено')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $this->assertSame('Змінено', $this->draft()->note);
        $this->assertNothingSubmitted();
    }

    public function test_signing_starts_on_the_page_of_the_stored_draft(): void
    {
        $this->createPage()->set('form.serviceId', (string) Str::uuid())
            ->call('prepareSignature')
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertRedirect($this->editUrl($this->draft()));

        $draft = $this->draft();
        $this->editPage($draft)
            ->assertSet('isSigningRequested', true)
            ->assertSeeHtml('wire:init="prepareSignature"')
            ->assertSeeLivewire(ServiceRequestRequestSubmission::class)
            ->call('prepareSignature')
            ->assertSet('isSigningRequested', false)
            ->assertDispatched('sign-service-request-request', uuid: $draft->uuid);

        $this->submission()->call('openSigning', $draft->uuid)->assertSet('showSignatureModal', true);

        $this->assertNothingSubmitted();
    }

    public function test_rejected_program_keeps_the_draft_and_does_not_open_the_signature(): void
    {
        $draft = $this->storedDraft(['form.programId' => (string) Str::uuid()]);
        $payloads = [];
        $api = $this->mock(ServiceRequestApi::class);
        $api->shouldReceive('prequalify')->twice()->andReturnUsing(
            function (string $patientUuid, array $payload) use (&$payloads): EHealthResponse {
                $payloads[] = $payload;

                return $this->validatedResponse(count($payloads) === 1
                    ? $this->qualifiedPrograms(ProgramQualificationStatus::INVALID, 'Послуга не входить до програми')
                    : $this->qualifiedPrograms());
            },
        );

        $this->submission()->call('openSigning', $draft->uuid)
            ->assertSet('showSignatureModal', false)
            ->assertSee('Послуга не входить до програми');
        $this->editPage($draft)->set('form.startTime', '15:45')->call('save')->assertHasNoErrors();
        $this->submission()->call('openSigning', $draft->uuid)->assertSet('showSignatureModal', true);

        $this->assertSame($draft->programId, data_get($payloads[0], 'programs.0.identifier.value'));
        $this->assertArrayNotHasKey('id', $payloads[0]['service_request']);
        $this->assertArrayNotHasKey('program', $payloads[0]['service_request']);
        $this->assertSame('2026-11-05T13:45:00Z', data_get($payloads[1], 'service_request.occurrence_period.start'));
        $this->assertSame(ServiceRequestStatus::DRAFT->value, $this->draft()->status);
    }

    public function test_refused_prequalification_is_shown_to_the_user(): void
    {
        $draft = $this->storedDraft(['form.programId' => (string) Str::uuid()]);
        $refusal = new EHealthValidationException(['error' => ['message' => 'Rejected by medical program']]);
        $this->mock(ServiceRequestApi::class)->shouldReceive('prequalify')->once()->andThrow($refusal);

        $this->submission()->call('openSigning', $draft->uuid)
            ->assertSet('showSignatureModal', false)
            ->assertSee($refusal->getFormattedMessage());
    }

    public function test_draft_is_checked_in_ehealth_without_opening_the_signature(): void
    {
        $draft = $this->storedDraft(['form.programId' => (string) Str::uuid()]);
        $this->mock(ServiceRequestApi::class)->shouldReceive('prequalify')->once()
            ->andReturn($this->validatedResponse($this->qualifiedPrograms()));

        $this->editPage($draft)
            ->call('prequalify')
            ->assertHasNoErrors()
            ->assertDispatched('prequalify-service-request-request', uuid: $draft->uuid);
        $this->submission()->call('prequalify', $draft->uuid)
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('referrals.prequalify_passed'));
    }

    public function test_program_requiring_a_care_plan_is_not_accepted_for_a_separate_service_request(): void
    {
        $programId = (string) Str::uuid();
        $this->cacheDictionary(MedicalProgramDictionary::KEY, [[
            'id' => $programId, 'name' => 'Реабілітація', 'type' => 'SERVICE', 'is_active' => true,
            'medical_program_settings' => ['care_plan_required' => true],
        ]]);

        $this->createPage()
            ->set('form.serviceId', (string) Str::uuid())
            ->set('form.programId', '')
            ->assertSet('isInCarePlan', false)
            ->set('form.programId', $programId)
            ->assertSet('isInCarePlan', true)
            ->assertSee(__('referrals.program_requires_care_plan'))
            ->set('isInCarePlan', false)
            ->call('save')
            ->assertHasErrors('form.programId');

        $this->assertSame(0, ServiceRequestRequest::wherePersonId($this->person->id)->count());
    }

    #[DataProvider('signedPeriods')]
    public function test_edited_period_is_signed_and_the_submission_is_followed(string $now, string $date, string $utcStart): void
    {
        $this->travelTo(CarbonImmutable::parse($now));
        Bus::fake();
        $draft = $this->storedDraft();
        $api = $this->mock(ServiceRequestApi::class);
        $api->shouldReceive('createSigned')->once()
            ->with($this->person->uuid, ['signed_data' => 'base64-signed-payload', 'signed_data_encoding' => 'base64'])
            ->andReturn($this->submittedJobResponse('service-request-job'));

        $this->editPage($draft)
            ->set('form.startedAt', $date)
            ->set('form.startTime', '10:00')
            ->set('form.endedAt', $date)
            ->set('form.endTime', '11:00')
            ->call('save')
            ->assertHasNoErrors();
        $this->submission()
            ->call('openSigning', $draft->uuid)
            ->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'synthetic-password')
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertDispatched('service-request-updated')
            ->assertSee(__('referrals.submission_pending'));
        $this->editPage($draft)->assertSet('isSubmissionPending', true);

        app(SignatureProvider::class)->shouldHaveReceived('signData')
            ->withArgs(static fn(array $payload): bool => $payload['id'] === $draft->uuid
                && $payload['occurrence_period']['start'] === $utcStart)
            ->once();
        $this->assertSame(ServiceRequestStatus::DRAFT->value, $this->draft()->status);
        $this->assertFalse($this->draft()->isEditableRequest());
    }

    public static function signedPeriods(): array
    {
        return [
            'winter time' => ['2026-11-05T12:00:00+02:00', '07.11.2026', '2026-11-07T08:00:00Z'],
            'summer time' => ['2026-07-02T12:00:00+03:00', '04.07.2026', '2026-07-04T07:00:00Z'],
        ];
    }

    #[DataProvider('missingSignatureFields')]
    public function test_missing_signature_field_keeps_the_modal_open(string $field): void
    {
        $this->submission()
            ->call('openSigning', $this->storedDraft()->uuid)
            ->set('form.knedp', $field === 'knedp' ? '' : 'ca-1')
            ->call(
                'sign',
                $field === 'keyContainer' ? '' : base64_encode('key-container'),
                $field === 'password' ? '' : 'synthetic-password',
            )
            ->assertHasErrors('form.' . $field)
            ->assertSet('showSignatureModal', true);

        app(SignatureProvider::class)->shouldNotHaveReceived('signData');
        $this->assertNothingSubmitted();
    }

    public static function missingSignatureFields(): array
    {
        return ['password' => ['password'], 'provider' => ['knedp'], 'key file' => ['keyContainer']];
    }

    public function test_draft_whose_start_passed_while_waiting_for_the_key_is_not_signed(): void
    {
        $component = $this->submission()
            ->call('openSigning', $this->storedDraft()->uuid)
            ->assertSet('showSignatureModal', true)
            ->set('form.knedp', 'ca-1');
        $this->travel(31)->minutes();

        $component->call('sign', base64_encode('key-container'), 'synthetic-password')
            ->assertSee(__('errors.ehealth.messages.occurrence_start_in_past'))
            ->assertSet('showSignatureModal', false);

        app(SignatureProvider::class)->shouldNotHaveReceived('signData');
        $this->assertNothingSubmitted();
    }

    #[DataProvider('uneditableStates')]
    public function test_submitted_service_request_is_not_overwritten(string $state): void
    {
        $draft = $this->storedDraft(['form.note' => 'Початкова']);
        $component = $this->editPage($draft);

        if ($state === 'submission') {
            Repository::serviceRequest()->beginSubmission($draft, ['status' => ServiceRequestStatus::ACTIVE->value]);
        } else {
            $draft->update(['status' => $state]);
        }

        $component->set('form.note', 'Змінена')->call('save')->assertSee(__('referrals.draft_not_editable'));

        $this->assertSame('Початкова', $this->draft()->note);
    }

    #[DataProvider('uneditableStates')]
    public function test_service_request_that_is_no_longer_a_draft_is_not_signed(string $state): void
    {
        $draft = $this->storedDraft();

        if ($state === 'submission') {
            Repository::serviceRequest()->beginSubmission($draft, ['status' => ServiceRequestStatus::ACTIVE->value]);
        } else {
            $draft->update(['status' => $state]);
        }

        $this->submission()
            ->call('openSigning', $draft->uuid)
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('referrals.draft_not_editable'));

        app(SignatureProvider::class)->shouldNotHaveReceived('signData');
    }

    public static function uneditableStates(): array
    {
        return ['submission' => ['submission'], 'active' => ['active'], 'cancelled' => ['cancelled']];
    }

    public function test_created_service_request_returns_to_the_encounter_with_its_number(): void
    {
        $draft = $this->storedDraft();
        $component = $this->editPage($draft);
        $draft->forceFill(['status' => ServiceRequestStatus::ACTIVE->value, 'requestNumber' => '1234-5678-9012-3456'])->save();

        $component->call('checkSubmission')
            ->assertRedirect(route('persons.encounters.package.show', [$this->legalEntity, $this->person, $this->encounter]));

        $this->assertSame(__('referrals.submission_created', ['number' => '1234-5678-9012-3456']), session('success'));

        $this->editPage($draft)
            ->assertSet('isReadonly', true)
            ->assertSee('1234-5678-9012-3456')
            ->assertDontSeeHtml('wire:click="save"');
    }

    public function test_unavailable_ehealth_keeps_the_submission_pending(): void
    {
        $draft = $this->storedDraft();
        Repository::serviceRequest()->beginSubmission($draft, ['status' => ServiceRequestStatus::ACTIVE->value]);
        $this->mock(ServiceRequestApi::class)->shouldReceive('getById')->once()
            ->with($this->person->uuid, $draft->uuid)
            ->andThrow(new EHealthValidationException(['error' => ['message' => 'Unavailable']]));

        $this->submission()
            ->call('sync', $draft->uuid)
            ->assertSee(__('referrals.submission_refresh_failed'))
            ->assertDispatched('service-request-updated');
        $this->editPage($draft)
            ->assertSet('isSubmissionPending', true)
            ->call('checkSubmission')
            ->assertNoRedirect();
    }

    public function test_draft_is_found_only_in_its_encounter_and_patient(): void
    {
        $draft = $this->storedDraft();
        $otherPatient = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'MALE']);

        foreach ([$this->createEncounter($this->person), $this->createEncounter($otherPatient)] as $encounter) {
            $this->get(route('persons.encounters.referrals.edit', [$this->legalEntity, $this->person, $encounter, $draft->id]))
                ->assertNotFound();
        }
    }

    #[DataProvider('priorities')]
    public function test_only_active_priorities_are_accepted(string $priority, bool $isValid): void
    {
        $component = $this->createPage()
            ->assertDontSee('Неактивний пріоритет')
            ->set('form.serviceId', (string) Str::uuid())
            ->set('form.priority', $priority)
            ->call('save');

        $isValid ? $component->assertHasNoErrors() : $component->assertHasErrors('form.priority');
        $this->assertSame($isValid ? 1 : 0, ServiceRequestRequest::wherePersonId($this->person->id)->count());
    }

    public static function priorities(): array
    {
        return ['urgent' => ['urgent', true], 'inactive' => ['retired', false], 'of medications' => ['asap', false]];
    }

    #[DataProvider('invalidPeriods')]
    public function test_invalid_period_is_not_stored(array $period, string $field): void
    {
        $component = $this->createPage()->set('form.serviceId', (string) Str::uuid());

        foreach ($period as $key => $value) {
            $component->set('form.' . $key, $value);
        }

        $component->call('save')->assertHasErrors('form.' . $field)->assertNoRedirect();
        $this->assertSame(0, ServiceRequestRequest::wherePersonId($this->person->id)->count());
    }

    public static function invalidPeriods(): array
    {
        $valid = ['startedAt' => '06.11.2026', 'startTime' => '10:00', 'endedAt' => '06.11.2026', 'endTime' => '11:00'];

        return [
            'start in the past' => [array_replace($valid, ['startedAt' => '05.11.2026']), 'startTime'],
            'end before start' => [array_replace($valid, ['endTime' => '09:59']), 'endedAt'],
            'impossible date' => [array_replace($valid, ['startedAt' => '31.02.2027']), 'startedAt'],
            'impossible hour' => [array_replace($valid, ['startTime' => '24:00']), 'startTime'],
            'time skipped in spring' => [
                ['startedAt' => '28.03.2027', 'startTime' => '03:30', 'endedAt' => '28.03.2027', 'endTime' => '05:00'],
                'startTime',
            ],
        ];
    }

    public function test_service_is_searched_in_the_catalog_and_sets_its_category(): void
    {
        $service = $this->catalogItem(['category' => 'laboratory_procedure', 'code' => '12515-00', 'name' => 'Обстеження крові']);
        $group = $this->catalogItem(['name' => 'Група обстежень', 'request_allowed' => true]);
        $blockedGroup = $this->catalogItem(['name' => 'Недоступна група', 'request_allowed' => false]);
        $this->cacheDictionary(ServiceDictionary::KEY, [$service, $group, $blockedGroup]);

        $this->createPage()
            ->set('serviceQuery', '12515')
            ->call('searchServices')
            ->assertSet('isServiceSearched', true)
            ->assertCount('foundServices', 1)
            ->call('selectService', $service['id'])
            ->assertSet('form.serviceId', $service['id'])
            ->assertSet('form.serviceType', 'service')
            ->assertSet('form.category', 'laboratory_procedure')
            ->assertSet('foundServices', [])
            ->assertSet('serviceQuery', '')
            ->call('selectServiceFromCatalog', ['id' => $group['id']])
            ->assertDispatched('encounter-referral-service-catalog-close')
            ->assertSet('form.serviceType', 'service_group')
            ->assertSet('form.category', '')
            ->call('selectService', $blockedGroup['id'])
            ->assertSee(__('care-plan.service_group_referral_not_allowed'))
            ->call('selectService', (string) Str::uuid())
            ->assertSee(__('referrals.service_unavailable'))
            ->assertSet('form.serviceId', $group['id']);

        $this->assertNothingSubmitted();
    }

    public function test_transfer_is_issued_to_a_division_of_the_destination(): void
    {
        $destinationUuid = (string) Str::uuid();
        $divisionUuid = (string) Str::uuid();
        $this->encounter = $this->createTransferEncounter($destinationUuid);
        $service = $this->catalogItem(['category' => 'counselling']);
        $this->cacheDictionary(ServiceDictionary::KEY, [$service]);
        $this->mock(DivisionApi::class)->shouldReceive('search')->with($destinationUuid)->andReturn($this->validatedResponse(
            new DivisionSearch([
                ['uuid' => $divisionUuid, 'name' => 'Стаціонар', 'type' => 'CLINIC'],
                ['uuid' => (string) Str::uuid(), 'name' => 'Аптека', 'type' => 'DRUGSTORE'],
            ]),
        ));

        $component = $this->createPage()
            ->assertSet('form.category', ServiceRequestDraftForm::TRANSFER_OF_CARE)
            ->assertSet('form.performer', $destinationUuid)
            ->assertCount('divisions', 1)
            ->call('selectService', $service['id'])
            ->assertSet('form.category', ServiceRequestDraftForm::TRANSFER_OF_CARE)
            ->call('save')
            ->assertHasErrors('form.locationReference')
            ->set('form.locationReference', (string) Str::uuid())
            ->call('save')
            ->assertHasErrors('form.locationReference')
            ->set('form.locationReference', $divisionUuid)
            ->call('save')
            ->assertHasNoErrors();

        $draft = $this->draft();
        $component->assertRedirect($this->editUrl($draft));
        $this->assertSame($destinationUuid, $draft->performer->value);
        $this->assertSame($divisionUuid, $draft->locationReference->value);
    }

    public function test_transfer_category_requires_a_transfer_discharge(): void
    {
        $this->createPage()
            ->set('form.serviceId', (string) Str::uuid())
            ->set('form.category', ServiceRequestDraftForm::TRANSFER_OF_CARE)
            ->call('save')
            ->assertHasErrors('form.category')
            ->assertSee(__('referrals.transfer_requires_discharge'));
    }

    protected function createPage(): Testable
    {
        return Livewire::test(EncounterServiceRequestRequestCreate::class, $this->pageParameters());
    }

    protected function submission(): Testable
    {
        return Livewire::test(ServiceRequestRequestSubmission::class, ['personId' => $this->person->id]);
    }

    protected function editPage(ServiceRequestRequest $draft): Testable
    {
        return Livewire::test(
            EncounterServiceRequestRequestEdit::class,
            $this->pageParameters() + ['referral' => $draft->id],
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function pageParameters(): array
    {
        return [
            'legalEntity' => $this->legalEntity,
            'person' => $this->person,
            'preperson' => null,
            'encounter' => $this->encounter,
        ];
    }

    protected function editUrl(ServiceRequestRequest $draft): string
    {
        return route('persons.encounters.referrals.edit', [$this->legalEntity, $this->person, $this->encounter, $draft->id]);
    }

    /**
     * The only service request of the patient as it is stored now.
     */
    protected function draft(): ServiceRequestRequest
    {
        return ServiceRequestRequest::wherePersonId($this->person->id)->sole();
    }

    /**
     * Draft stored from the create page with the given form values.
     *
     * @param  array<string, mixed>  $values
     */
    protected function storedDraft(array $values = []): ServiceRequestRequest
    {
        $component = $this->createPage()->set('form.serviceId', (string) Str::uuid());

        foreach ($values as $property => $value) {
            $component->set($property, $value);
        }

        $component->call('save')->assertHasNoErrors();

        return $this->draft();
    }

    protected function cacheDictionary(string $key, array $items): void
    {
        Cache::forever($key, $items);
        Cache::forever($key . ':fresh', true);
    }

    /**
     * Service of the catalog, or a group of services when it has no category.
     */
    protected function catalogItem(array $attributes): array
    {
        return $attributes + [
            'id' => (string) Str::uuid(),
            'code' => Str::upper(Str::random(6)),
            'name' => 'Послуга',
            'is_active' => true,
            'request_allowed' => true,
        ];
    }

    protected function validatedResponse(ProgramQualificationGetMany|DivisionSearch $validated): EHealthResponse
    {
        return new EHealthResponse(
            new PsrResponse(200, [], json_encode(['data' => $validated], JSON_THROW_ON_ERROR)),
            static fn(): ProgramQualificationGetMany|DivisionSearch => $validated,
        );
    }

    protected function assertNothingSubmitted(): void
    {
        Http::assertNotSent(static fn($request): bool => $request->method() === 'POST');
    }

    protected function createEncounter(Person $person, string $class = 'AMB'): Encounter
    {
        return Encounter::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $person->id,
            'status' => EncounterStatus::FINISHED->value,
            'episode_id' => Identifier::create(['value' => (string) Str::uuid()])->id,
            'class_id' => Coding::create(['code' => $class, 'system' => 'eHealth/encounter_classes'])->id,
            'type_id' => CodeableConcept::create()->id,
            'ehealth_inserted_at' => now(),
        ]);
    }

    protected function createTransferEncounter(string $destinationUuid): Encounter
    {
        $encounter = $this->createEncounter($this->person, 'INPATIENT');

        EncounterHospitalization::create([
            'encounter_id' => $encounter->id,
            'destination_id' => Identifier::create(['value' => $destinationUuid])->id,
            'discharge_disposition_id' => Coding::create([
                'code' => 'transfer_general',
                'system' => 'eHealth/encounter_discharge_disposition',
            ])->id,
        ]);

        return $encounter;
    }
}
