<?php

declare(strict_types=1);

namespace Tests\Feature\Referral;

use App\Classes\eHealth\Api\Patient\ServiceRequest as PatientServiceRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\ServiceRequest\ModelProcessed;
use App\Livewire\DiagnosticReport\DiagnosticReportCreate;
use App\Livewire\EncounterPackage\EncounterPackageComponent;
use App\Livewire\Procedure\ProcedureCreate;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\ServiceRequestRequestRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\StoresServiceRequests;
use Tests\TestCase;

class ServiceRequestFhirPersistenceTest extends TestCase
{
    use DatabaseTransactions;
    use StoresServiceRequests;

    private function person(): Person
    {
        return Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'MALE', 'patient_signed' => true, 'process_disclosure_data_consent' => true]);
    }

    private function resource(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/ServiceRequest/resource.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_complete_resource_round_trip_and_repeat_import_are_lossless(): void
    {
        $person = $this->person();
        $resource = $this->resource();
        $record = $this->storeServiceRequestResource($resource, $person->id);
        $counts = [DB::table('identifiers')->count(), DB::table('codings')->count(), DB::table('quantities')->count()];
        $this->assertEquals($resource, $this->serviceRequestResource($record));
        $this->storeServiceRequestResource($resource, $person->id);
        $this->assertSame($counts, [DB::table('identifiers')->count(), DB::table('codings')->count(), DB::table('quantities')->count()]);
        $actual = $this->serviceRequestResource($record);
        $this->assertSame($resource['occurrencePeriod'], $actual['occurrencePeriod']);
        $this->assertSame($resource['basedOn'], $actual['basedOn']);
        $this->assertSame(1.23456789, $actual['quantity']['value']);
        $this->assertSame(0.0, $actual['remainingQuantity']['value']);
        $this->assertNull($record->employeeId, 'An unknown external author must not become the current employee.');
    }

    public function test_validated_response_is_stored_with_its_author_and_replaces_the_previous_details(): void
    {
        $person = $this->person();
        $employee = Employee::factory()->create(['uuid' => data_get($this->resource(), 'requesterEmployee.identifier.value')]);
        $repo = app(ServiceRequestRequestRepository::class);
        $response = $this->serviceRequestResponseData($this->resource(), $person->uuid);

        $record = $repo->sync($this->serviceRequestDetails($response), $person);

        $this->assertSame($employee->id, $record->employeeId);
        $this->assertSame($person->uuid, $record->subjectReference->value);
        $this->assertSame('0000-0000-0000-0000', $record->requestNumber);
        $this->assertSame(data_get($this->resource(), 'basedOn.1.identifier.value'), $record->basedOn->value);
        $this->assertSame([
            ['uuid' => data_get($this->resource(), 'supportingInfo.0.identifier.value'), 'type' => 'diagnostic_report'],
            ['uuid' => data_get($this->resource(), 'supportingInfo.1.identifier.value'), 'type' => 'episode_of_care'],
        ], $record->supportingInfo);

        unset($response['program'], $response['note'], $response['based_on'], $response['occurrence_period']);
        $updated = $repo->sync($this->serviceRequestDetails($response), $person);

        $this->assertSame($record->id, $updated->id);
        $this->assertNull($updated->programId);
        $this->assertNull($updated->programReference);
        $this->assertNull($updated->note);
        $this->assertNull($updated->basedOn);
        $this->assertNull($updated->occurrencePeriod);
    }

    public function test_clearing_an_ordered_collection_does_not_delete_other_collections(): void
    {
        $person = $this->person();
        $resource = $this->resource();
        $this->storeServiceRequestResource($resource, $person->id);
        $resource['supportingInfo'] = [];
        $record = $this->storeServiceRequestResource($resource, $person->id);
        $actual = $this->serviceRequestResource($record);
        $this->assertSame([], $actual['supportingInfo']);
        $this->assertCount(2, $actual['reasonReference']);
        $this->assertCount(2, $actual['basedOn']);
    }

    public function test_cross_patient_uuid_cannot_overwrite_a_resource(): void
    {
        $record = $this->storeServiceRequestResource($this->resource(), $this->person()->id);
        try {
            $this->storeServiceRequestResource($this->resource(), $this->person()->id);
            $this->fail('Cross-patient identity must be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertSame($record->personId, ServiceRequestRequest::findOrFail($record->id)->personId);
        }
    }

    public function test_over_precision_quantity_rolls_back_the_entire_import(): void
    {
        $resource = $this->resource();
        $resource['quantity']['value'] = 1.12345678901;
        try {
            $this->storeServiceRequestResource($resource, $this->person()->id);
            $this->fail('Precision must not be silently lost.');
        } catch (InvalidArgumentException) {
            $this->assertDatabaseMissing('service_request_requests', ['uuid' => $resource['id']]);
        }
    }
    public function test_exponent_and_large_decimal_precision_are_never_silently_lost(): void
    {
        $person = $this->person();
        foreach ([1e-20, 1e14] as $value) {
            $resource = $this->resource();
            $resource['quantity']['value'] = $value;
            try {
                $this->storeServiceRequestResource($resource, $person->id);
                $this->fail('Unsupported numeric precision must be rejected.');
            } catch (InvalidArgumentException) {
                $this->assertDatabaseMissing('service_request_requests', ['uuid' => $resource['id']]);
            }
        }
        $resource['quantity']['value'] = 1e-10;
        $record = $this->storeServiceRequestResource($resource, $person->id);
        $this->assertSame(1e-10, $this->serviceRequestResource($record)['quantity']['value']);
    }

    public function test_occurrence_datetime_retains_the_instant_and_precision(): void
    {
        $resource = $this->resource();
        unset($resource['occurrencePeriod']);
        $resource['occurrenceDateTime'] = '2026-11-01T12:20:30.000+02:00';
        $record = $this->storeServiceRequestResource($resource, $this->person()->id);
        $this->assertSame('2026-11-01T10:20:30.000000Z', $this->serviceRequestResource($record)['occurrenceDateTime']);
    }
    public function test_execution_progress_never_becomes_the_canonical_clinical_status(): void
    {
        $repo = app(ServiceRequestRequestRepository::class);
        $record = $this->storeServiceRequestResource($this->resource(), $this->person()->id);
        $processed = new ModelProcessed();
        $processed->localStatus = 'in_progress';
        $processed->programProcessingStatus = 'in_progress';
        $repo->storeProcessed($record, $processed);
        $this->assertSame('in_progress', $record->status);
        $actual = $this->serviceRequestResource($record);
        $this->assertSame('active', $actual['status']);
        $this->assertSame('in_progress', $actual['programProcessingStatus']);
        $recalled = new ModelProcessed();
        $recalled->status = 'recalled';
        $repo->storeProcessed($record, $recalled);
        $this->assertSame('recalled', $this->serviceRequestResource($record)['status']);
    }

    public function test_end_only_occurrence_period_survives_the_complete_migration_sequence(): void
    {
        $resource = $this->resource();
        $record = $this->storeServiceRequestResource($resource, $this->person()->id);
        $resource['occurrencePeriod'] = ['end' => '2026-11-01T23:59:59.123456Z'];
        $this->storeServiceRequestResource($resource, $record->personId);
        $record->refresh();
        $this->assertSame($resource['occurrencePeriod'], $this->serviceRequestResource($record)['occurrencePeriod']);
        $this->assertNull($record->occurrencePeriod->getRawOriginal('start'));
    }

    public static function clinicalReferralComponents(): array
    {
        return [
            'procedure' => [ProcedureCreate::class],
            'diagnostic report' => [DiagnosticReportCreate::class],
            'encounter package' => [EncounterPackageComponent::class],
        ];
    }

    #[DataProvider('clinicalReferralComponents')]
    public function test_selected_referral_import_uses_full_details_in_each_clinical_component(string $componentClass): void
    {
        $person = $this->person();
        $resource = $this->resource();
        $resource['subject'] = ['identifier' => ['value' => $person->uuid, 'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'patient']]]]];
        $this->mockReferralDetails($person, $resource['id'], $resource);
        $component = $this->referralSearchComponent($person, $resource['id'], $componentClass);

        $details = (new ReflectionMethod($component, 'getSearchedElectronicReferral'))->invoke($component, $resource['id']);
        (new ReflectionMethod($component, 'storeElectronicReferralsIfMissing'))->invoke($component, [['referral' => $details, 'employee' => new Employee()]]);

        $repo = app(ServiceRequestRequestRepository::class);
        $record = $repo->findByUuid($resource['id']);
        $this->assertNotNull($record);
        $this->assertEquals($resource, $this->serviceRequestResource($record));
        $this->assertSame('service_group', data_get($this->serviceRequestResource($record), 'code.identifier.type.coding.0.code'));
    }

    public function test_already_local_selected_referral_does_not_require_another_remote_read(): void
    {
        $person = $this->person();
        $resource = $this->resource();
        $record = $this->storeServiceRequestResource($resource, $person->id);
        $this->mock(PatientServiceRequestApi::class)->shouldNotReceive('getById');
        $component = $this->referralSearchComponent($person, $resource['id']);

        (new ReflectionMethod($component, 'storeElectronicReferralIfMissing'))->invoke($component, $resource['id'], new Employee());

        $this->assertEquals($resource, $this->serviceRequestResource($record));
        $this->assertSame(1, ServiceRequestRequest::whereUuid($resource['id'])->count());
    }

    public function test_a_local_referral_of_another_patient_is_not_silently_skipped(): void
    {
        $resource = $this->resource();
        $this->storeServiceRequestResource($resource, $this->person()->id);
        $this->mock(PatientServiceRequestApi::class)->shouldNotReceive('getById');
        $component = $this->referralSearchComponent($this->person(), $resource['id']);

        $this->expectException(InvalidArgumentException::class);
        (new ReflectionMethod($component, 'getSearchedElectronicReferral'))->invoke($component, $resource['id']);
    }

    public function test_a_uuid_not_in_the_search_results_cannot_be_imported(): void
    {
        $person = $this->person();
        $uuid = (string) Str::uuid();
        $this->mock(PatientServiceRequestApi::class)->shouldNotReceive('getById');
        $component = $this->referralSearchComponent($person, (string) Str::uuid());

        $this->assertNull((new ReflectionMethod($component, 'getSearchedElectronicReferral'))->invoke($component, $uuid));
        $this->assertDatabaseMissing('service_request_requests', ['uuid' => $uuid]);
    }

    public function test_selected_referral_keeps_the_validated_ehealth_details(): void
    {
        $person = $this->person();
        $resource = $this->serviceRequestResponseData($this->resource(), $person->uuid);
        $this->mockReferralDetails($person, $resource['id'], $resource);
        $component = $this->referralSearchComponent($person, $resource['id']);

        $details = (new ReflectionMethod($component, 'getSearchedElectronicReferral'))->invoke($component, $resource['id']);

        $this->assertInstanceOf(ServiceRequestDetails::class, $details);
        $this->assertSame($resource, $details->all());
    }

    public static function mismatchedReferralDetails(): array
    {
        return ['referral UUID' => ['id'], 'patient UUID' => ['subject']];
    }

    #[DataProvider('mismatchedReferralDetails')]
    public function test_mismatched_remote_details_are_rejected_before_import(string $field): void
    {
        $person = $this->person();
        $resource = $this->resource();
        $uuid = $resource['id'];
        if ($field === 'id') {
            $resource['id'] = (string) Str::uuid();
            $resource['subject'] = ['identifier' => ['value' => $person->uuid]];
        } else {
            $resource['subject'] = ['identifier' => ['value' => (string) Str::uuid()]];
        }
        $this->mockReferralDetails($person, $uuid, $resource);
        $component = $this->referralSearchComponent($person, $uuid);

        try {
            (new ReflectionMethod($component, 'storeElectronicReferralIfMissing'))->invoke($component, $uuid, new Employee());
            $this->fail('Mismatched referral identity must block import.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseMissing('service_request_requests', ['uuid' => $uuid]);
            $this->assertDatabaseMissing('service_request_requests', ['uuid' => $resource['id']]);
        }
    }

    public function test_failed_detail_read_does_not_import_the_display_summary(): void
    {
        $person = $this->person();
        $uuid = $this->resource()['id'];
        $component = $this->referralSearchComponent($person, $uuid);
        $this->mock(PatientServiceRequestApi::class)->shouldReceive('getById')->once()
            ->andThrow(new \App\Exceptions\EHealth\EHealthConnectionException('Synthetic remote failure'));

        try {
            (new ReflectionMethod($component, 'storeElectronicReferralIfMissing'))->invoke($component, $uuid, new Employee());
            $this->fail('A failed detail read must block import.');
        } catch (\App\Exceptions\EHealth\EHealthConnectionException) {
            $this->assertDatabaseMissing('service_request_requests', ['uuid' => $uuid]);
        }
    }

    private function referralSearchComponent(Person $person, string $uuid, string $componentClass = ProcedureCreate::class): object
    {
        $component = new $componentClass();
        $component->personId = $person->id;
        $component->patientUuid = $person->uuid;
        $component->electronicReferralSearchResults = [$uuid => [
            'id' => $uuid, 'requisition' => '0000-1111-2222-3333',
            'category' => 'Діагностична процедура', 'service' => ['id' => 'display-service'],
        ]];

        return $component;
    }

    private function mockReferralDetails(Person $person, string $uuid, array $details): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn($this->serviceRequestDetails($details));
        $this->mock(PatientServiceRequestApi::class)->shouldReceive('getById')->once()
            ->with($person->uuid, $uuid)->andReturn($response);
    }
}
