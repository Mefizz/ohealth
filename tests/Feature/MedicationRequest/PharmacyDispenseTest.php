<?php

declare(strict_types=1);

namespace Tests\Feature\MedicationRequest;

use App\Classes\eHealth\Api\Patient\MedicationDispense as MedicationDispenseApi;
use App\Classes\eHealth\Api\Patient\MedicationRequest as MedicationRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\MedicationDispenseDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Livewire\MedicationRequest\MedicationRequestIndex;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\User;
use App\Contracts\SignatureProvider;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PharmacyDispenseTest extends TestCase
{
    use DatabaseTransactions;

    protected const string REQUEST_ID = 'b075f148-7f93-4fc2-b2ec-2d81b19a9b7b';

    protected const string PROGRAM_ID = '6ee844fd-9f4d-4457-9eda-22aa506be4c4';

    protected const string PARTICIPANT_ID = '64c06ebc-0266-4645-85f0-7a6900d7dfbe';

    protected const string MEDICATION_ID = '787b6ef1-1d3a-4129-849c-87716c9a2130';

    protected const string DISPENSE_ID = 'a89f6a26-4221-4597-a1d2-542d5e40b565';

    protected LegalEntity $pharmacy;

    protected User $user;

    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cipher.api.domain' => 'https://cipher.invalid']);
        Cache::put('knedp_certificate_authority', [], 60);

        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PHARMACY')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PHARMACY']);

        $this->pharmacy = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $this->pharmacy);

        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Pharmacy',
            'last_name' => 'Owner',
            'tax_id' => '1234567890',
            'birth_date' => '1980-01-01',
            'gender' => 'MALE',
        ]);

        $this->user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'pharm_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $division = Division::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Аптека 1',
            'type' => 'DRUGSTORE',
            'email' => 'div@example.com',
            'is_active' => true,
            'legal_entity_id' => $this->pharmacy->id,
            'status' => 'ACTIVE',
            'mountain_group' => false,
        ]);

        $this->employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Pharmacist',
            'employee_type' => 'PHARMACIST',
            'status' => \App\Enums\Status::APPROVED->value,
            'legal_entity_id' => $this->pharmacy->id,
            'division_id' => $division->id,
            'is_active' => true,
            'position' => 'Pharmacist',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $this->user->id,
            'party_id' => $party->id,
        ]);

        $this->user->employees()->attach($this->employee->id);
        if (config('permission.teams')) {
            setPermissionsTeamId($this->pharmacy->id);
        }
        $this->grantMedicalEventAbilities($this->user, [
            'medication_request:read_pharm',
            'medication_dispense:write',
            'medication_dispense:process',
        ]);
    }

    public function test_pharmacy_legal_entity_is_detected(): void
    {
        $this->pharmacy->load('type');

        $this->assertTrue($this->pharmacy->isPharmacy());
    }

    public function test_search_finds_prescription_by_request_number(): void
    {
        $this->actingAs($this->user);
        $this->fakeMedicationRequestApi(['*' => Http::response(['data' => [$this->medicationRequest()]])]);

        Livewire::test(MedicationRequestIndex::class)
            ->set('requestNumber', '000070k06mtxk8m8')
            ->call('search')
            ->assertSet('requestNumber', '0000-70K0-6MTX-K8M8')
            ->assertSet('hasSearched', true)
            ->assertSet('searchResults.0.id', self::REQUEST_ID)
            ->assertSee('Аміодарон 200мг таблетки');
    }

    public function test_search_rejects_response_without_medical_program(): void
    {
        $this->actingAs($this->user);
        $this->fakeMedicationRequestApi([
            '*' => Http::response(['data' => [Arr::except($this->medicationRequest(), 'medical_program')]]),
        ]);

        Livewire::test(MedicationRequestIndex::class)
            ->set('requestNumber', '0000-70K0-6MTX-K8M8')
            ->call('search')
            ->assertSet('hasSearched', false)
            ->assertSet('searchResults', []);
    }

    public function test_request_is_not_selected_when_program_does_not_allow_it(): void
    {
        $this->actingAs($this->user);
        $this->fakeMedicationRequestApi([
            '*/actions/qualify' => Http::response(['data' => [$this->program('INVALID')]]),
            '*' => Http::response(['data' => [$this->medicationRequest()]]),
        ]);

        Livewire::test(MedicationRequestIndex::class)
            ->set('requestNumber', '0000-70K0-6MTX-K8M8')
            ->call('search')
            ->call('selectRequest', self::REQUEST_ID)
            ->assertSet('form.medicationRequestId', '')
            ->assertSee('Innm not on the list');
    }

    public function test_price_is_required_for_program_funded_by_nhs(): void
    {
        $this->actingAs($this->user);
        $this->fakeMedicationRequestApi([
            '*/actions/qualify' => Http::response(['data' => [$this->program('VALID')]]),
            '*' => Http::response(['data' => [$this->medicationRequest()]]),
        ]);

        Livewire::test(MedicationRequestIndex::class)
            ->set('requestNumber', '0000-70K0-6MTX-K8M8')
            ->call('search')
            ->call('selectRequest', self::REQUEST_ID)
            ->set('form.code', '1234')
            ->set('form.medicationQty', '10')
            ->call('openDispenseSignature')
            ->assertHasErrors(['form.medicationQty', 'form.sellPrice', 'form.discountAmount', 'form.paymentAmount'])
            ->assertSet('showSignatureModal', false);
    }

    public function test_dispense_signs_created_dispense_and_flashes_success(): void
    {
        $this->actingAs($this->user);
        $this->fakeMedicationRequestApi([
            '*/actions/qualify' => Http::response(['data' => [$this->program('VALID')]]),
            '*' => Http::response(['data' => [$this->medicationRequest()]]),
        ]);

        $createResponse = Mockery::mock(EHealthResponse::class);
        $createResponse->shouldReceive('validate')->andReturn(
            new MedicationDispenseDetails(['id' => self::DISPENSE_ID, 'status' => 'NEW'])
        );
        $createResponse->shouldReceive('getData')->andReturn(['id' => self::DISPENSE_ID, 'status' => 'NEW']);
        $processResponse = Mockery::mock(EHealthResponse::class);
        $processResponse->shouldReceive('validate')->andReturn(
            new MedicationDispenseDetails(['id' => self::DISPENSE_ID, 'status' => 'PROCESSED'])
        );

        $dispenseApi = Mockery::mock(MedicationDispenseApi::class);
        $dispenseApi->shouldReceive('create')
            ->once()
            ->with(['medication_dispense' => [
                'medication_request_id' => self::REQUEST_ID,
                'dispensed_at' => today()->toDateString(),
                'division_id' => $this->employee->division->uuid,
                'medical_program_id' => self::PROGRAM_ID,
                'dispense_details' => [[
                    'program_medication_id' => self::PARTICIPANT_ID,
                    'medication_id' => self::MEDICATION_ID,
                    'medication_qty' => 20.0,
                    'sell_price' => 18.65,
                    'sell_amount' => 373.0,
                    'discount_amount' => 0.0,
                ]],
            ]], '1234')
            ->andReturn($createResponse);
        $dispenseApi->shouldReceive('process')
            ->once()
            ->with(self::DISPENSE_ID, [
                'signed_medication_dispense' => 'signed-base64',
                'signed_content_encoding' => 'base64',
            ])
            ->andReturn($processResponse);
        $this->app->instance(MedicationDispenseApi::class, $dispenseApi);

        $signature = Mockery::mock(SignatureProvider::class);
        $signature->shouldReceive('signData')
            ->once()
            ->withArgs(static fn (array $data): bool => $data === [
                'id' => self::DISPENSE_ID,
                'status' => 'NEW',
                'payment_amount' => 373.0,
            ])
            ->andReturn('signed-base64');
        $signature->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $this->instance(SignatureProvider::class, $signature);

        Livewire::test(MedicationRequestIndex::class)
            ->set('requestNumber', '0000-70K0-6MTX-K8M8')
            ->call('search')
            ->call('selectRequest', self::REQUEST_ID)
            ->assertSet('form.participantId', self::PARTICIPANT_ID)
            ->set('form.code', '1234')
            ->set('form.medicationQty', '20')
            ->set('form.sellPrice', '18.65')
            ->set('form.discountAmount', '0')
            ->set('form.paymentAmount', '373')
            ->set('form.knedp', 'acsk_test')
            ->call('sign', base64_encode('key-container'), '12345678')
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('medication-requests.pharmacy.messages.dispensed'))
            ->assertNotDispatched('flashMessage');
    }

    /**
     * Bind the medication request client with the given responses: the stubs of the HTTP factory have to be copied to it.
     *
     * @param  array  $responses
     * @return void
     */
    protected function fakeMedicationRequestApi(array $responses): void
    {
        Http::fake($responses);
        $factory = Http::getFacadeRoot();
        $api = new MedicationRequestApi($factory);
        $api->stub((function () {
            return $this->stubCallbacks;
        })->call($factory));

        $this->app->instance(MedicationRequestApi::class, $api);
    }

    /**
     * Medication request as eHealth returns it to a pharmacy user.
     *
     * @return array
     */
    protected function medicationRequest(): array
    {
        return [
            'id' => self::REQUEST_ID,
            'status' => 'ACTIVE',
            'request_number' => '0000-70K0-6MTX-K8M8',
            'created_at' => '2026-12-01',
            'started_at' => '2026-12-01',
            'ended_at' => '2026-12-31',
            'dispense_valid_from' => '2026-12-01',
            'dispense_valid_to' => '2026-12-31',
            'intent' => 'order',
            'category' => 'community',
            'person' => ['short_name' => 'Петро І. І.', 'age' => 35],
            'medical_program' => [
                'id' => self::PROGRAM_ID,
                'name' => 'Доступні ліки',
                'funding_source' => 'NHS',
                'mr_blank_type' => 'F-1',
            ],
            'medication_info' => [
                'medication_id' => (string) Str::uuid(),
                'medication_name' => 'Аміодарон 200мг таблетки',
                'form' => 'PILL',
                'medication_qty' => 20,
            ],
        ];
    }

    /**
     * Result of checking the medical program.
     *
     * @param  string  $status
     * @return array
     */
    protected function program(string $status): array
    {
        return [
            'program_id' => self::PROGRAM_ID,
            'program_name' => 'Доступні ліки',
            'status' => $status,
            'rejection_reason' => $status === 'INVALID' ? 'Innm not on the list' : null,
            'participants' => [[
                'id' => self::PARTICIPANT_ID,
                'medication_id' => self::MEDICATION_ID,
                'medication_name' => 'Аміодарон',
                'package_min_qty' => 20,
            ]],
        ];
    }
}
