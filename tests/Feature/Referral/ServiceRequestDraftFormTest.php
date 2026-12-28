<?php

declare(strict_types=1);

namespace Tests\Feature\Referral;

use App\Dto\ServiceRequest\DraftForm as DraftFormData;
use App\Dto\ServiceRequest\Ehealth as EhealthData;
use App\Dto\ServiceRequest\Model as ServiceRequestData;
use App\Enums\Person\ServiceRequestStatus;
use App\Enums\ResourceType;
use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestDraftForm;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

class ServiceRequestDraftFormTest extends TestCase
{
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-05 12:00:00');
        $this->mockBasicDictionaries(['SERVICE_REQUEST_PRIORITY' => ['routine' => 'Планове', 'urgent' => 'Ургентне']]);
        Cache::forever(MedicalProgramDictionary::KEY, []);
        Cache::forever(MedicalProgramDictionary::KEY . ':fresh', true);
    }

    public function test_form_is_mapped_to_the_documented_create_payload(): void
    {
        $form = $this->form();
        $payload = objectMapper()->map($form, EhealthData::class)->toArray();

        $this->assertSame($form->uuid, $payload['id']);
        $this->assertSame(ServiceRequestStatus::ACTIVE->value, $payload['status']);
        $this->assertSame('order', $payload['intent']);
        $this->assertSame('routine', $payload['priority']);
        $this->assertSame('counselling', data_get($payload, 'category.coding.0.code'));
        $this->assertSame($this->reference('service_group', $form->serviceId), $payload['code']);
        $this->assertSame($this->reference('medical_program', $form->programId), $payload['program']);
        $this->assertSame($this->reference('encounter', $form->encounterUuid), $payload['context']);
        $this->assertSame($this->reference('employee', $form->requesterEmployeeUuid), $payload['requester_employee']);
        $this->assertSame($this->reference('legal_entity', $form->requesterLegalEntityUuid), $payload['requester_legal_entity']);
        $this->assertSame([$this->reference('condition', $form->reasonReference[0]['uuid'])], $payload['reason_reference']);
        $this->assertSame(['value' => 2.5, 'system' => 'SERVICE_UNIT', 'code' => 'PIECE'], $payload['quantity']);
        $this->assertSame(['auth_method_id' => $form->informWith], $payload['inform_with']);
        $this->assertSame(['start' => '2026-11-10T08:30:00Z', 'end' => '2026-12-10T09:45:00Z'], $payload['occurrence_period']);
        $this->assertSame([], array_intersect(
            ['note', 'supporting_info', 'performer', 'location_reference', 'performer_type'],
            array_keys($payload),
        ));
    }

    public function test_performer_is_sent_only_for_a_transfer_to_another_legal_entity(): void
    {
        $form = $this->form();
        $form->performer = (string) Str::uuid();
        $form->locationReference = (string) Str::uuid();
        $form->performerType = 'THERAPIST';

        $this->assertArrayNotHasKey('performer', objectMapper()->map($form, EhealthData::class)->toArray());

        $form->category = ServiceRequestDraftForm::TRANSFER_OF_CARE;
        $payload = objectMapper()->map($form, EhealthData::class)->toArray();

        $this->assertSame($this->reference('legal_entity', $form->performer), $payload['performer']);
        $this->assertSame($this->reference('division', $form->locationReference), $payload['location_reference']);
        $this->assertSame('THERAPIST', data_get($payload, 'performer_type.coding.0.code'));
    }

    public function test_stored_draft_fills_the_form_with_the_same_values(): void
    {
        $person = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
        $form = $this->form();
        $form->patientUuid = $person->uuid;
        $form->note = 'Примітка';

        $record = Repository::serviceRequest()->save(
            objectMapper()->map($form, ServiceRequestData::class),
            new ServiceRequestRequest(['person_id' => $person->id]),
        );
        $restored = objectMapper()->map($record->fresh(), DraftFormData::class);

        $this->assertSame(ServiceRequestStatus::DRAFT->value, $record->status);
        $this->assertTrue($record->fresh()->isEditableRequest());

        foreach (get_object_vars($restored) as $field => $value) {
            $this->assertEquals($form->{$field}, $value, $field);
        }
    }

    public function test_period_must_start_in_the_future_and_end_after_its_start(): void
    {
        $form = $this->form();
        $form->startedAt = '04.11.2026';
        $form->endedAt = '03.11.2026';

        try {
            $form->validateWithPeriod($form->rulesForStoring());
            $this->fail('The period in the past must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertEqualsCanonicalizing(['form.startTime', 'form.endedAt'], array_keys($exception->errors()));
        }
    }

    public function test_transfer_requires_an_allowed_division_and_is_rejected_without_a_discharge(): void
    {
        $form = $this->form();
        $form->category = ServiceRequestDraftForm::TRANSFER_OF_CARE;

        $this->assertSame(['form.category'], $this->invalidFields($form));

        $form->performer = (string) Str::uuid();
        $form->locationReference = (string) Str::uuid();

        $this->assertSame(['form.locationReference'], $this->invalidFields($form, [(string) Str::uuid()]));
        $this->assertSame([], $this->invalidFields($form, [$form->locationReference]));
    }

    /**
     * Fields the storing rules reject.
     *
     * @param  ServiceRequestDraftForm  $form
     * @param  list<string>  $divisionUuids
     * @return list<string>
     */
    protected function invalidFields(ServiceRequestDraftForm $form, array $divisionUuids = []): array
    {
        try {
            $form->validateWithPeriod($form->rulesForStoring($divisionUuids));
        } catch (ValidationException $exception) {
            return array_keys($exception->errors());
        }

        return [];
    }

    /**
     * Valid form of a service request for a group of services.
     *
     * @return ServiceRequestDraftForm
     */
    protected function form(): ServiceRequestDraftForm
    {
        $component = new class extends Component
        {
            public ServiceRequestDraftForm $form;
        };
        $form = new ServiceRequestDraftForm($component, 'form');
        $component->form = $form;

        $form->uuid = (string) Str::uuid();
        $form->patientUuid = (string) Str::uuid();
        $form->encounterUuid = (string) Str::uuid();
        $form->requesterEmployeeUuid = (string) Str::uuid();
        $form->requesterLegalEntityUuid = (string) Str::uuid();
        $form->serviceId = (string) Str::uuid();
        $form->serviceType = ResourceType::SERVICE_GROUP->value;
        $form->category = 'counselling';
        $form->quantity = 2.5;
        $form->startedAt = '10.11.2026';
        $form->startTime = '10:30';
        $form->endedAt = '10.12.2026';
        $form->endTime = '11:45';
        $form->programId = (string) Str::uuid();
        $form->informWith = (string) Str::uuid();
        $form->reasonReference = [['uuid' => (string) Str::uuid(), 'type' => ResourceType::CONDITION->value]];

        return $form;
    }

    /**
     * Reference in the format of the eHealth API.
     *
     * @param  string  $type
     * @param  string  $uuid
     * @return array
     */
    protected function reference(string $type, string $uuid): array
    {
        return ['identifier' => ['type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $type]]], 'value' => $uuid]];
    }
}
