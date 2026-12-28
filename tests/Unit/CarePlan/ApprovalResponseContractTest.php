<?php

declare(strict_types=1);

namespace Tests\Unit\CarePlan;

use App\Classes\eHealth\Api\Approval;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Models\CarePlan;
use App\Models\MedicalEvents\Sql\Approval as ApprovalModel;
use App\Models\Person\Person as Patient;
use App\Services\MedicalEvents\PatientApprovalService;
use GuzzleHttp\Psr7\Response;
use Mockery;
use Tests\TestCase;
use App\Classes\eHealth\Api\Person;
use App\Enums\Person\AuthenticationMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

class ApprovalResponseContractTest extends TestCase
{
    public function test_cancellation_propagates_an_esoz_error_without_updating_the_approval(): void
    {
        $patient = new Patient();
        $patient->uuid = 'patient';
        $plan = new CarePlan();
        $plan->setRelation('person', $patient);
        $approval = Mockery::mock(ApprovalModel::class)->makePartial();
        $approval->uuid = 'approval';
        $approval->setRelation('approvable', $plan);
        $approval->shouldNotReceive('update');

        $api = Mockery::mock(Approval::class);
        $api->shouldNotReceive('verify');
        $api->shouldReceive('cancelApproval')->once()->with('patient', 'approval')
            ->andThrow(new EHealthResponseException(new EHealthResponse(new Response(503))));
        $this->instance(Approval::class, $api);

        $this->expectException(EHealthResponseException::class);
        app(PatientApprovalService::class)->cancel($approval);
    }

    public function test_patient_approval_url_and_filters_are_preserved(): void
    {
        $filters = ['granted_resource_type' => 'care_plan', 'granted_resources' => 'plan'];
        $response = new EHealthResponse(new Response(200, [], '{"data":[]}'));
        $api = Mockery::mock(Approval::class)->makePartial();
        $api->shouldReceive('get')->once()->with('/api/patients/patient/approvals', $filters)->andReturn($response);

        $this->assertSame($response, $api->getPatientApprovals('patient', $filters));
    }

    public static function verificationAcknowledgements(): array
    {
        return [
            'empty 200' => [200, ''],
            'empty 204' => [204, ''],
            'empty object' => [200, '{}'],
            'empty data' => [200, '{"data":{}}'],
            'null data' => [200, '{"data":null}'],
            'metadata acknowledgement' => [200, '{"data":{},"meta":{"code":200,"type":"object","request_id":"synthetic"}}'],
        ];
    }

    public static function malformedApprovalLists(): array
    {
        return [
            'missing data' => ['{"paging":{"page_number":1,"total_pages":1}}'],
            'empty object' => ['{}'],
            'metadata only' => ['{"meta":{"code":200}}'],
            'null data' => ['{"data":null,"paging":{"page_number":1,"total_pages":1}}'],
            'missing paging' => ['{"data":[]}'],
            'missing total pages' => ['{"data":[],"paging":{"page_number":1}}'],
            'missing current page' => ['{"data":[],"paging":{"total_pages":1}}'],
            'non-list data' => ['{"data":{"unexpected":{}},"paging":{"page_number":1,"total_pages":1}}'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedApprovalLists')]
    public function test_incomplete_approval_snapshots_are_rejected(string $body): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        (new \ReflectionMethod(Approval::class, 'validateApprovalList'))->invoke(
            new Approval(),
            new EHealthResponse(new Response(200, [], $body)),
        );
    }

    public static function completeApprovalPages(): array
    {
        return [
            'runtime spelling' => [['page_number' => 1, 'total_pages' => 1]],
            'documented spelling' => [['page' => 1, 'total_pages' => 1]],
            'empty collection' => [['page_number' => 1, 'total_pages' => 0]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('completeApprovalPages')]
    public function test_complete_empty_approval_snapshots_are_accepted(array $paging): void
    {
        $this->assertTrue((new \ReflectionMethod(Approval::class, 'validateApprovalList'))->invoke(
            new Approval(),
            new EHealthResponse(new Response(200, [], json_encode(['data' => [], 'paging' => $paging], JSON_THROW_ON_ERROR))),
        )->isEmpty());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('verificationAcknowledgements')]
    public function test_verification_accepts_a_success_acknowledgement_without_a_full_resource(int $status, string $body): void
    {
        $api = new Approval();
        $response = new EHealthResponse(new Response($status, [], $body));
        $method = new \ReflectionMethod(Approval::class, 'validateVerification');

        $this->assertTrue($method->invoke($api, $response)->isEmpty());
    }

    public function test_verification_rejects_a_malformed_acknowledgement(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        (new \ReflectionMethod(Approval::class, 'validateVerification'))->invoke(
            new Approval(),
            new EHealthResponse(new Response(200, [], '{"data":"untrusted"}')),
        );
    }

    public function test_person_validation_and_mapping_preserve_the_representative_confirmation_method(): void
    {
        $api = new Person();
        $response = new EHealthResponse(new Response(200, [], json_encode(['data' => [[
            'id' => '11111111-1111-4111-8111-111111111111',
            'type' => 'THIRD_PERSON',
            'value' => '22222222-2222-4222-8222-222222222222',
            'reference' => ['type' => 'OTP', 'phone_number' => '+38093*****85'],
        ]]], JSON_THROW_ON_ERROR)));

        $validated = (new ReflectionMethod(Person::class, 'validateAuthMethods'))->invoke($api, $response);
        $mapped = (new ReflectionMethod(Person::class, 'mapAuthMethods'))->invoke($api, $validated);

        $this->assertSame(AuthenticationMethod::OTP, AuthenticationMethod::confirmationMethod($mapped[0]));
        $this->assertSame('+38093*****85', AuthenticationMethod::confirmationPhone($mapped[0]));
    }

    public static function unresolvedConfirmationMethods(): array
    {
        return [
            'unknown' => [['type' => 'UNKNOWN']],
            'not available' => [['type' => 'NA']],
            'noncanonical type' => [['type' => 'offline']],
            'unresolved representative' => [['type' => 'THIRD_PERSON']],
            'unsupported reference alias' => [['type' => 'THIRD_PERSON', 'authentication_reference' => ['type' => 'OFFLINE']]],
            'unsupported camel reference alias' => [['type' => 'THIRD_PERSON', 'authenticationReference' => ['type' => 'OFFLINE']]],
        ];
    }

    #[DataProvider('unresolvedConfirmationMethods')]
    public function test_unknown_confirmation_types_never_imply_document_confirmation(array $method): void
    {
        $this->assertNull(AuthenticationMethod::confirmationMethod($method));
    }
}
