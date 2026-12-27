<?php

declare(strict_types=1);

namespace Tests\Feature\Referral;

use App\Classes\eHealth\Api\Patient\ServiceRequest as ServiceRequestApi;
use App\Classes\eHealth\EHealthResponse;
use App\Contracts\SignatureProvider;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\ServiceRequest\ServiceRequestCancellation;
use App\Livewire\ServiceRequest\ServiceRequestMemo;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsServiceRequestResponses;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\TestCase;

class ServiceRequestCancellationTest extends TestCase
{
    use BuildsServiceRequestResponses;
    use CompositionTestFixtures;
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    private Person $person;

    private User $user;

    private ServiceRequestRequest $record;

    private MockInterface $api;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('uk');
        Http::preventStrayRequests();
        Notification::fake();
        Bus::fake();
        $this->mockBasicDictionaries([
            'eHealth/service_request_cancel_reasons' => ['entered-in-error' => 'Помилка'],
            'eHealth/service_request_recall_reasons' => ['synthetic-reason' => 'Причина'],
        ]);

        $context = $this->compositionFixture(scopes: ['service_request:read', 'service_request:cancel', 'service_request:recall']);
        $this->person = $context['person'];
        $this->user = $context['user'];
        $this->record = $this->storeRecord($context['legalEntity']->uuid);

        $this->api = Mockery::mock(ServiceRequestApi::class);
        $this->instance(ServiceRequestApi::class, $this->api);
    }

    public function test_cancellation_signs_the_service_request_as_ehealth_keeps_it(): void
    {
        $snapshot = $this->snapshot() + ['remote_extension' => ['flag' => false, 'empty' => []]];
        $this->fakeDetails($snapshot);
        $reason = [
            'coding' => [['system' => 'eHealth/service_request_cancel_reasons', 'code' => 'entered-in-error']],
            'text' => 'Помилка',
        ];
        $this->expectSigned([
            ...$snapshot,
            'status_reason' => $reason,
            'explanatory_letter' => 'Synthetic explanation',
        ]);
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('getStatusCode')->andReturn(201);
        $response->shouldReceive('validate')->andReturn($this->serviceRequestDetails([
            ...$snapshot,
            'status' => 'entered_in_error',
            'status_reason' => $reason,
            'explanatory_letter' => 'Synthetic explanation',
        ]));
        $this->api->shouldReceive('cancel')->once()
            ->with($this->person->uuid, $this->record->uuid, ['signed_data' => 'signed', 'signed_data_encoding' => 'base64'])
            ->andReturn($response);

        $this->sign($this->cancellationComponent('cancel-service-request'), 'entered-in-error')
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertDispatched('service-request-updated')
            ->assertSee(__('care-plan.referral_cancel_success'));

        $record = $this->record->fresh();
        $this->assertSame('entered_in_error', $record->status);
        $this->assertSame('Synthetic explanation', $record->explanatoryLetter);
    }

    public function test_recall_keeps_the_status_until_the_job_is_processed(): void
    {
        $this->fakeDetails($this->snapshot());
        $this->expectSigned();
        $this->api->shouldReceive('recall')->once()
            ->with($this->person->uuid, $this->record->uuid, ['signed_data' => 'signed', 'signed_data_encoding' => 'base64'])
            ->andReturn($this->submittedJobResponse('synthetic-recall'));

        $this->sign($this->cancellationComponent('recall-service-request'), 'synthetic-reason')
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('care-plan.submission_pending'));

        $this->assertSame('active', $this->record->fresh()->status);
        $link = $this->record->ehealthLinks()->firstOrFail();
        $this->assertSame('/jobs/synthetic-recall', $link->href);
        $this->assertSame('service_request:recall', $link->job->request_data['requiredScope']);
        Bus::assertBatched(static fn ($batch): bool => $batch->jobs->first() instanceof RemoteEHealthLinksProcessing);

        RemoteEHealthLinksProcessing::finishSubmission(
            $link,
            ['status' => 'processed', 'result' => ['id' => $this->record->uuid, 'status' => 'recalled']],
            $this->user,
        );
        $this->assertSame('recalled', $this->record->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('foreignDetails')]
    public function test_details_that_do_not_match_the_selected_service_request_are_not_signed(array $changes): void
    {
        $this->fakeDetails(array_replace_recursive($this->snapshot(), $changes));
        $this->fakeSigner()->shouldNotReceive('signData');
        $this->api->shouldNotReceive('cancel');

        $this->sign($this->cancellationComponent('cancel-service-request'), 'entered-in-error')
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('referrals.messages.action_unavailable'));

        $this->assertSame('active', $this->record->fresh()->status);
    }

    public static function foreignDetails(): array
    {
        return [
            'another service request' => [['id' => '10050000-0000-4000-8000-000000000999']],
            'another patient' => [['subject' => ['identifier' => ['value' => '10050000-0000-4000-8000-000000000998']]]],
            'no longer active' => [['status' => 'completed']],
        ];
    }

    public function test_failed_details_keep_the_modal_open_and_are_not_signed(): void
    {
        $this->fakeSigner()->shouldNotReceive('signData');
        $this->api->shouldReceive('getById')->once()->andThrow($this->refusal(503));
        $this->api->shouldNotReceive('cancel');

        $this->sign($this->cancellationComponent('cancel-service-request'), 'entered-in-error')
            ->assertSet('showSignatureModal', true)
            ->assertNotDispatched('service-request-updated');
    }

    public function test_reason_and_explanation_are_required(): void
    {
        $this->fakeSigner()->shouldNotReceive('signData');
        $this->api->shouldNotReceive('getById', 'cancel');

        $this->cancellationComponent('cancel-service-request')
            ->set('form.knedp', 'synthetic-knedp')
            ->set('form.statusReason', 'synthetic-reason')
            ->set('form.explanatoryLetter', '  ')
            ->call('sign', base64_encode('key-container'), 'password')
            ->assertHasErrors(['form.statusReason', 'form.explanatoryLetter'])
            ->assertSet('showSignatureModal', true);
    }

    public function test_service_request_of_another_legal_entity_or_patient_is_not_opened(): void
    {
        $this->fakeSigner();
        $foreign = $this->storeRecord((string) Str::uuid());

        $this->cancellationComponent('cancel-service-request', $foreign->uuid)
            ->assertSet('showSignatureModal', false)
            ->assertSet('form.cancellingId', '')
            ->assertSee(__('referrals.messages.action_unavailable'));

        $stranger = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1992-01-01', 'gender' => 'FEMALE']);
        Livewire::test(ServiceRequestCancellation::class, ['personId' => $stranger->id])
            ->dispatch('cancel-service-request', uuid: $this->record->uuid)
            ->assertSet('showSignatureModal', false);
    }

    public function test_sms_is_sent_again(): void
    {
        $this->api->shouldReceive('resendSms')->once()
            ->with($this->person->uuid, $this->record->uuid)
            ->andReturn($this->submittedJobResponse('synthetic-sms'));

        Livewire::test(ServiceRequestMemo::class, ['personId' => $this->person->id])
            ->dispatch('resend-service-request-sms', uuid: $this->record->uuid)
            ->assertSee(__('care-plan.referral_sms_resent'));
    }

    public function test_forbidden_sms_is_explained(): void
    {
        $this->api->shouldReceive('resendSms')->once()->andThrow($this->refusal(403));

        Livewire::test(ServiceRequestMemo::class, ['personId' => $this->person->id])
            ->dispatch('resend-service-request-sms', uuid: $this->record->uuid)
            ->assertSee(__('care-plan.referral_sms_forbidden'));
    }

    public function test_memo_is_passed_to_the_browser(): void
    {
        $this->record->forceFill(['requestNumber' => 'AB12-CD34-EF56-GH78'])->save();

        Livewire::test(ServiceRequestMemo::class, ['personId' => $this->person->id])
            ->dispatch('print-service-request', uuid: $this->record->uuid)
            ->assertDispatched('service-request-memo-prepared', static fn (string $name, array $params): bool => str_contains($params['html'], 'AB12-CD34-EF56-GH78')
                && str_contains($params['html'], 'data:image/png;base64,')
                && str_contains($params['html'], __('referrals.memo.title'))
                && str_contains($params['html'], __('care-plan.referral_status.active')));
    }

    /**
     * Store an active service request of the patient issued by the given legal entity.
     */
    private function storeRecord(string $legalEntityUuid): ServiceRequestRequest
    {
        $resource = json_decode(file_get_contents(base_path('tests/Fixtures/ServiceRequest/resource.json')), true, flags: JSON_THROW_ON_ERROR);
        $resource['id'] = (string) Str::uuid();
        $resource['requesterLegalEntity']['identifier']['value'] = $legalEntityUuid;

        return Repository::serviceRequest()->storeResource($resource, $this->person->id);
    }

    /**
     * Service request of the patient as eHealth returns it.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return $this->serviceRequestResponseData(
            Repository::serviceRequest()->getResource($this->record),
            $this->person->uuid,
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function fakeDetails(array $snapshot): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('getData')->andReturn($snapshot);
        $response->shouldReceive('validate')->andReturn($this->serviceRequestDetails($snapshot));
        $this->api->shouldReceive('getById')->once()->with($this->person->uuid, $this->record->uuid)->andReturn($response);
    }

    private function fakeSigner(): MockInterface
    {
        $signer = Mockery::mock(SignatureProvider::class);
        $signer->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $this->instance(SignatureProvider::class, $signer);

        return $signer;
    }

    /**
     * @param  array<string, mixed>|null  $content  Any content when null
     */
    private function expectSigned(?array $content = null): void
    {
        $this->fakeSigner()->shouldReceive('signData')->once()
            ->withArgs(static fn (array $data): bool => $content === null || $data === $content)
            ->andReturn('signed');
    }

    protected function cancellationComponent(string $event, ?string $uuid = null): Testable
    {
        return Livewire::test(ServiceRequestCancellation::class, ['personId' => $this->person->id])
            ->dispatch($event, uuid: $uuid ?? $this->record->uuid);
    }

    private function sign(Testable $component, string $reason): Testable
    {
        return $component
            ->set('form.knedp', 'synthetic-knedp')
            ->set('form.statusReason', $reason)
            ->set('form.explanatoryLetter', 'Synthetic explanation')
            ->call('sign', base64_encode('key-container'), 'password');
    }

    private function refusal(int $status): EHealthResponseException
    {
        return new EHealthResponseException(new ClientResponse(
            new Response($status, [], json_encode(['error' => ['message' => 'Synthetic refusal']], JSON_THROW_ON_ERROR))
        ));
    }
}
