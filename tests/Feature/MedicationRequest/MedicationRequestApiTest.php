<?php

declare(strict_types=1);

namespace Tests\Feature\MedicationRequest;

use App\Classes\eHealth\Api\Patient\MedicationRequest;
use App\Classes\eHealth\Api\Patient\MedicationRequestRequest;
use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestGetMany;
use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationGetMany;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsMedicationRequestResponses;
use Tests\TestCase;

class MedicationRequestApiTest extends TestCase
{
    use BuildsMedicationRequestResponses;

    protected const string PERSON = '22222222-2222-4222-8222-222222222222';

    protected const string ID = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ehealth.api.domain', 'https://ehealth.invalid');
        Http::preventStrayRequests();
    }

    public static function singleResourceEndpoints(): array
    {
        $signed = ['signed_content_encoding' => 'base64'];
        $reason = ['block_reason_code' => 'suspicion'];

        return [
            'create' => [MedicationRequestRequest::class, 'create', [['medication_request_request' => ['intent' => 'order']]], 'POST', '/api/medication_request_requests'],
            'sign' => [MedicationRequestRequest::class, 'sign', [self::ID, $signed], 'PATCH', '/api/medication_request_requests/' . self::ID . '/actions/sign'],
            'reject a request' => [MedicationRequestRequest::class, 'reject', [self::ID], 'PATCH', '/api/medication_request_requests/' . self::ID . '/actions/reject'],
            'request by id' => [MedicationRequestRequest::class, 'getById', [self::PERSON, self::ID], 'GET', '/api/persons/' . self::PERSON . '/medication_request_requests/' . self::ID],
            'prescription by id' => [MedicationRequest::class, 'getById', [self::PERSON, self::ID], 'GET', '/api/persons/' . self::PERSON . '/medication_requests/' . self::ID],
            'reject a prescription' => [MedicationRequest::class, 'reject', [self::ID, $signed], 'PATCH', '/api/medication_requests/' . self::ID . '/actions/reject'],
            'resend' => [MedicationRequest::class, 'resendSms', [self::ID], 'PATCH', '/api/medication_requests/' . self::ID . '/actions/resend'],
            'block' => [MedicationRequest::class, 'block', [self::ID, $reason], 'PATCH', '/api/medication_requests/' . self::ID . '/actions/block'],
            'unblock' => [MedicationRequest::class, 'unblock', [self::ID, $reason], 'PATCH', '/api/medication_requests/' . self::ID . '/actions/unblock'],
        ];
    }

    #[DataProvider('singleResourceEndpoints')]
    public function test_documented_endpoint_returns_a_validated_resource(string $api, string $method, array $arguments, string $verb, string $path): void
    {
        Http::fake(['*' => Http::response(['data' => $this->medicationRequestResource()])]);

        $details = $this->fakedMedicationApi($api)->{$method}(...$arguments)->validate();

        $this->assertInstanceOf(MedicationRequestDetails::class, $details);
        $this->assertSame(self::ID, $details->get('id'));
        $this->assertSame(0.123456789, data_get($details, 'medication_info.medication_qty'));
        $this->assertSame('Synthetic instruction', data_get($details, 'dosage_instruction.0.text'));
        Http::assertSent(static fn(Request $request): bool => $request->method() === $verb
            && parse_url($request->url(), PHP_URL_PATH) === $path);
    }

    public static function listEndpoints(): array
    {
        return [
            'requests of the patient' => [MedicationRequestRequest::class, 'getBySearchParams', '/api/persons/' . self::PERSON . '/medication_request_requests'],
            'requests of the care plan' => [MedicationRequestRequest::class, 'getByCarePlan', '/api/care_plans/' . self::PERSON . '/medication_request_requests'],
            'prescriptions of the patient' => [MedicationRequest::class, 'getBySearchParams', '/api/persons/' . self::PERSON . '/medication_requests'],
            'prescriptions of the care plan' => [MedicationRequest::class, 'getByCarePlan', '/api/care_plans/' . self::PERSON . '/medication_requests'],
        ];
    }

    #[DataProvider('listEndpoints')]
    public function test_documented_list_returns_a_collection(string $api, string $method, string $path): void
    {
        Http::fake(['*' => Http::response(['data' => [$this->medicationRequestResource()]])]);

        $list = $this->fakedMedicationApi($api)->{$method}(self::PERSON, ['status' => 'NEW'])->validate();

        $this->assertInstanceOf(MedicationRequestGetMany::class, $list);
        $this->assertInstanceOf(MedicationRequestDetails::class, $list->first());
        Http::assertSent(static fn(Request $request): bool => parse_url($request->url(), PHP_URL_PATH) === $path
            && $request['status'] === 'NEW');
    }

    public static function malformedFields(): array
    {
        return array_map(static fn(string $field): array => [$field], [
            'id', 'status', 'person.id', 'employee', 'medication_info.medication_id', 'dosage_instruction', 'medical_program.id',
        ]);
    }

    #[DataProvider('malformedFields')]
    public function test_malformed_prescription_is_not_accepted(string $field): void
    {
        Http::fake(['*' => Http::response(['data' => Arr::except($this->medicationRequestResource(), $field)])]);

        $this->expectException(ValidationException::class);

        $this->fakedMedicationApi(MedicationRequest::class)->getById(self::PERSON, self::ID)->validate();
    }

    public function test_request_is_accepted_without_the_patient_when_it_is_created(): void
    {
        Http::fake(['*' => Http::response(['data' => Arr::except($this->medicationRequestResource(), 'person')], 201)]);

        $this->assertNull($this->fakedMedicationApi(MedicationRequestRequest::class)->create([])->validate()->get('person'));
    }

    public function test_prequalification_returns_the_checked_programs(): void
    {
        Http::fakeSequence()
            ->push(['data' => [['program_id' => self::ID, 'program_name' => 'Доступні ліки', 'status' => 'INVALID', 'rejection_reason' => 'Відмова']]])
            ->push(['data' => [['program_id' => self::ID, 'status' => 'unknown']]]);
        $api = $this->fakedMedicationApi(MedicationRequestRequest::class);

        $programs = $api->prequalify(['programs' => [['id' => self::ID]]])->validate();

        $this->assertInstanceOf(ProgramQualificationGetMany::class, $programs);
        $this->assertSame('Відмова', $programs->first()->get('rejection_reason'));
        $this->expectException(ValidationException::class);
        $api->prequalify(['programs' => [['id' => self::ID]]])->validate();
    }

    public function test_memo_for_the_patient_is_validated(): void
    {
        Http::fakeSequence()
            ->push(['data' => ['id' => self::ID, 'printout_form' => '<html></html>']])
            ->push(['data' => ['id' => self::ID]]);
        $api = $this->fakedMedicationApi(MedicationRequest::class);

        $this->assertSame('<html></html>', $api->getPrintoutForm(self::PERSON, self::ID)->validate()['printout_form']);
        $this->expectException(ValidationException::class);
        $api->getPrintoutForm(self::PERSON, self::ID)->validate();
    }
}
