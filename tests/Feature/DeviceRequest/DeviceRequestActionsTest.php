<?php

declare(strict_types=1);

namespace Tests\Feature\DeviceRequest;

use App\Classes\eHealth\Api\Patient\DeviceDispense as DeviceDispenseApi;
use App\Classes\eHealth\Api\Patient\DeviceRequest as DeviceRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Classes\eHealth\Middleware\CheckSessionToken;
use App\Contracts\SignatureProvider;
use App\Enums\JobStatus;
use App\Enums\Person\DeviceRequestStatus;
use App\Http\Middleware\EnsureSingleSession;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\DeviceRequest\DeviceRequestCancellation;
use App\Livewire\DeviceRequest\DeviceRequestCompletion;
use App\Livewire\DeviceRequest\DeviceRequestDispenses;
use App\Livewire\DeviceRequest\DeviceRequestMemo;
use App\Livewire\Person\Records\PatientDeviceRequestView;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\Person\Person;
use App\Models\User;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\DictionaryManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsDeviceRequestResponses;
use Tests\Concerns\CachesDeviceDictionaries;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\Feature\Composition\UsesCompositionDictionaries;
use Tests\TestCase;

class DeviceRequestActionsTest extends TestCase
{
    use BuildsDeviceRequestResponses;
    use CachesDeviceDictionaries;
    use CompositionTestFixtures;
    use DatabaseTransactions;
    use UsesCompositionDictionaries;

    protected const string DISPENSE = 'aaaaaaaa-1111-4111-8111-111111111111';

    protected const string PHONE = '+38050*****33';

    protected LegalEntity $legalEntity;

    protected Person $person;

    protected Employee $employee;

    protected User $user;

    protected string $uuid;

    /**
     * Content passed to the signature provider.
     *
     * @var array<string, mixed>
     */
    protected array $signedContent = [];

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('uk');
        config()->set('ehealth.api.domain', 'https://ehealth.invalid');
        Http::preventStrayRequests();
        Bus::fake();
        Notification::fake();
        $this->withoutVite();
        $this->cacheDeviceDictionaries();
        $this->cacheReasons();

        $fixture = $this->compositionFixture(scopes: [
            'person:read', 'patient_summary:read', 'device_request:read', 'device_request:revoke', 'device_request:mark_in_error',
            'device_request:complete', 'device_request:resend', 'device_dispense:read',
        ]);
        $this->legalEntity = $fixture['legalEntity'];
        $this->person = $fixture['person'];
        $this->employee = $fixture['employee'];
        $this->user = $fixture['user'];
        $this->uuid = (string) Str::uuid();
        $this->user->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($this->user, 'ehealth');
        $this->withSession(['ehealth_legal_entity_uuid' => $this->legalEntity->uuid]);
        $this->withoutMiddleware([EnsureSingleSession::class, CheckSessionToken::class]);

        $signer = Mockery::mock(SignatureProvider::class);
        $signer->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $signer->shouldReceive('signData')->andReturnUsing(function (array $content): string {
            $this->signedContent = $content;

            return 'base64-signed-payload';
        });
        $this->instance(SignatureProvider::class, $signer);
    }

    public static function cancellations(): array
    {
        return [
            'revoke' => ['openRevocation', 'revoke', 'revoked', 'device_request_revoke_reasons', DeviceRequestStatus::REVOKED],
            'mark in error' => ['openMarkingInError', 'mark_in_error', 'entered_in_error', 'device_request_mark_in_error_reasons', DeviceRequestStatus::ENTERED_IN_ERROR],
        ];
    }

    #[DataProvider('cancellations')]
    public function test_status_change_signs_full_remote_resource_and_follows_the_job(
        string $open,
        string $action,
        string $signedStatus,
        string $dictionary,
        DeviceRequestStatus $status,
    ): void {
        $resource = $this->resource(['undocumented' => ['kept' => true]]);
        $this->answer($resource);

        $this->sign($open)
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertDispatched('device-request-updated')
            ->assertSee(__('device-requests.messages.change_pending'));

        $this->assertEquals([
            ...$resource,
            'status' => $signedStatus,
            'status_reason' => ['coding' => [['system' => $dictionary, 'code' => 'wrong']], 'text' => 'Пояснення'],
        ], $this->signedContent);
        Http::assertSent(fn(Request $request): bool => $request->method() === 'PATCH'
            && str_ends_with($request->url(), "/{$this->person->uuid}/device_requests/$this->uuid/actions/$action")
            && $request->data() === ['signed_data' => 'base64-signed-payload']);
        $record = $this->record();
        $this->assertSame(DeviceRequestStatus::ACTIVE->value, $record->status);
        $this->assertTrue($record->isSubmissionPending());

        $this->processJob($record, JobStatus::PROCESSED, $this->resource(['status' => $status->value]));

        $this->assertSame($status->value, $record->refresh()->status);
        $this->assertFalse($record->isSubmissionPending());
    }

    public function test_rejected_change_keeps_the_status_and_can_be_repeated(): void
    {
        $this->answer($this->resource());
        $this->sign('openRevocation');
        $record = $this->record();

        $this->processJob($record, JobStatus::FAILED);

        $this->assertSame(DeviceRequestStatus::ACTIVE->value, $record->refresh()->status);
        $this->sign('openRevocation')->assertSee(__('device-requests.messages.change_pending'));
    }

    public function test_change_is_not_submitted_twice(): void
    {
        $this->answer($this->resource());
        $this->sign('openRevocation');
        $this->sign('openRevocation');

        $this->assertSame(1, $this->sentActions('revoke'));
    }

    public function test_mark_in_error_requires_explanation(): void
    {
        $this->answer($this->resource());

        $this->sign('openMarkingInError', '')->assertHasErrors('form.explanation')->assertSet('showSignatureModal', true);

        $this->assertSame([], $this->signedContent);
    }

    public function test_reason_of_the_other_action_is_not_accepted(): void
    {
        $this->answer($this->resource());

        $this->sign('openRevocation', reason: 'unknown')->assertHasErrors('form.statusReason');

        $this->assertSame([], $this->signedContent);
    }

    public static function unavailableChanges(): array
    {
        return [
            'revoked is not revoked again' => ['openRevocation', ['status' => 'revoked']],
            'completed is not revoked' => ['openRevocation', ['status' => 'completed']],
            'already marked in error' => ['openMarkingInError', ['status' => 'entered-in-error']],
            'issued by another legal entity' => ['openRevocation', ['requester_legal_entity' => 'foreign']],
            'issued for another patient' => ['openRevocation', ['subject' => 'foreign']],
        ];
    }

    #[DataProvider('unavailableChanges')]
    public function test_unavailable_change_is_not_signed(string $open, array $attributes): void
    {
        $foreign = $this->deviceReference('legal_entity', (string) Str::uuid());
        $this->answer($this->resource(array_map(static fn(string $value): string|array => $value === 'foreign' ? $foreign : $value, $attributes)));

        $this->sign($open)->assertSet('showSignatureModal', false)->assertSee(__('referrals.messages.action_unavailable'));

        $this->assertSame([], $this->signedContent);
        $this->assertSame(0, DeviceRequestRequest::count());
    }

    public function test_malformed_device_request_is_not_signed(): void
    {
        $resource = $this->resource();
        unset($resource['requisition']);
        $this->answer($resource);

        $this->sign('openRevocation')->assertSee(__('device-requests.messages.invalid_response'));

        $this->assertSame([], $this->signedContent);
    }

    public function test_request_without_quantity_can_be_completed(): void
    {
        $this->answer($this->resource(['quantity' => null, 'remaining_quantity' => null]));

        $this->actionComponent(DeviceRequestCompletion::class)
            ->call('complete', $this->uuid)
            ->assertDispatched('device-request-updated')
            ->assertSee(__('device-requests.messages.change_pending'));

        $this->assertSame(1, $this->sentActions('complete'));
        $this->processJob($this->record(), JobStatus::PROCESSED, $this->resource(['status' => 'completed']));
        $this->assertSame(DeviceRequestStatus::COMPLETED->value, $this->record()->status);
    }

    public function test_request_with_quantity_cannot_be_manually_completed(): void
    {
        $this->answer($this->resource());

        $this->actionComponent(DeviceRequestCompletion::class)
            ->call('complete', $this->uuid)
            ->assertSee(__('device-requests.validation.complete_without_quantity'));

        $this->assertSame(0, $this->sentActions('complete'));
    }

    public function test_only_an_active_request_is_completed(): void
    {
        $this->answer($this->resource(['status' => 'revoked', 'quantity' => null]));

        $this->actionComponent(DeviceRequestCompletion::class)
            ->call('complete', $this->uuid)
            ->assertSee(__('device-requests.validation.active_request_required'));

        $this->assertSame(0, $this->sentActions('complete'));
    }

    public function test_sms_is_once_even_without_local_request(): void
    {
        $this->answer($this->resource(), $this->authentication());

        $this->resend()->assertSet('showSmsModal', false)->assertSee(__('device-requests.messages.sms_accepted'));
        $this->assertDatabaseHas('device_request_sms_resends', ['device_request_uuid' => $this->uuid, 'person_uuid' => $this->person->uuid]);
        $this->resend()->assertSee(__('device-requests.validation.sms_already_attempted'));

        $this->assertSame(1, $this->sentActions('resend'));
    }

    public function test_sms_of_a_stored_request_is_confirmed_by_the_job(): void
    {
        $this->storeRequest();
        $this->answer($this->resource(), $this->authentication());
        $this->resend();

        $this->processJob($this->record(), JobStatus::PROCESSED);

        $this->assertDatabaseMissing('device_request_sms_resends', ['device_request_uuid' => $this->uuid, 'confirmed_at' => null]);
        $this->assertNotNull($this->record()->smsResentAt);
        $this->assertSame(DeviceRequestStatus::ACTIVE->value, $this->record()->status);
    }

    public function test_sms_rejected_by_the_job_can_be_sent_again(): void
    {
        $this->storeRequest();
        $this->answer($this->resource(), $this->authentication());
        $this->resend();

        $this->processJob($this->record(), JobStatus::FAILED);

        $this->assertDatabaseMissing('device_request_sms_resends', ['device_request_uuid' => $this->uuid]);
        $this->assertSame(DeviceRequestStatus::ACTIVE->value, $this->record()->status);
    }

    public function test_phone_change_blocks_sms_before_the_attempt(): void
    {
        $this->answer($this->resource(), $this->authentication());
        $memo = $this->actionComponent(DeviceRequestMemo::class)->call('openSms', $this->uuid)->set('form.isPhoneConfirmed', true);
        $this->answer($this->resource(), $this->authentication(['phone_number' => '+38067*****44']));

        $memo->call('resendSms')
            ->assertHasErrors('form.isPhoneConfirmed')
            ->assertSet('form.phone', '+38067*****44')
            ->assertSet('form.isPhoneConfirmed', false);

        $this->assertDatabaseMissing('device_request_sms_resends', ['device_request_uuid' => $this->uuid]);
        $this->assertSame(0, $this->sentActions('resend'));
    }

    public function test_sms_requires_the_confirmed_phone(): void
    {
        $this->answer($this->resource(), $this->authentication());

        $this->actionComponent(DeviceRequestMemo::class)
            ->call('openSms', $this->uuid)
            ->assertSee(self::PHONE)
            ->call('resendSms')
            ->assertHasErrors('form.isPhoneConfirmed');

        $this->assertSame(0, $this->sentActions('resend'));
    }

    public static function failedAnswers(): array
    {
        return [
            'timeout keeps the attempt' => [null, true],
            'server error keeps the attempt' => [500, true],
            'conflict deletes the attempt' => [409, false],
            'validation error deletes the attempt' => [422, false],
        ];
    }

    #[DataProvider('failedAnswers')]
    public function test_sms_attempt_is_kept_unless_ehealth_rejects_it(?int $statusCode, bool $isKept): void
    {
        $this->answer($this->resource(), $this->authentication(), ['*/actions/resend' => $statusCode === null
            ? static fn() => throw new ConnectionException('Timeout')
            : Http::response(['error' => ['message' => 'Synthetic failure', 'type' => 'request_conflict']], $statusCode)]);

        $this->resend()->assertDontSee(__('device-requests.messages.sms_accepted'));

        $this->assertSame($isKept, $this->app['db']->table('device_request_sms_resends')->where('device_request_uuid', $this->uuid)->exists());
    }

    public function test_a5_printout_includes_patient_funding_code_and_parameters(): void
    {
        $this->answer(
            $this->resource([
                'requester' => ['display_value' => 'Лікар', ...$this->deviceReference('employee', $this->employee->uuid)],
                'requester_legal_entity' => ['display_value' => 'Заклад', ...$this->deviceReference('legal_entity', $this->legalEntity->uuid)],
            ]),
            $this->authentication(['type' => 'OFFLINE'], '4321'),
        );

        $this->actionComponent(DeviceRequestMemo::class)
            ->call('printMemo', $this->uuid)
            ->assertDispatched('device-request-memo-prepared', function (string $event, array $parameters): bool {
                foreach (['size: A5', 'AAAA-1111-BBBB-2222', '4321', 'NHS', $this->person->fullName, 'Заклад', 'Лікар', '2026-12-05', 'Ні', '30221', self::SYSTEM, 'Тест-смужки'] as $text) {
                    $this->assertStringContainsString($text, $parameters['html']);
                }

                return true;
            });
    }

    public function test_program_printout_without_auth_method_requires_code(): void
    {
        $this->answer($this->resource());

        $this->actionComponent(DeviceRequestMemo::class)
            ->call('printMemo', $this->uuid)
            ->assertNotDispatched('device-request-memo-prepared')
            ->assertSee(__('device-requests.validation.print_code_unavailable'));
    }

    public function test_dispenses_are_shown_with_the_details_of_the_opened_request(): void
    {
        $this->answer($this->resource());

        $this->actionComponent(DeviceRequestDispenses::class)
            ->call('open', $this->uuid)
            ->assertSet('showDispenses', true)
            ->assertSee('06.11.2026')
            ->call('showDetails', self::DISPENSE)
            ->assertSet('details.uuid', self::DISPENSE)
            ->assertSee(__('device-requests.labels.dispense_details'));

        Http::assertSent(fn(Request $request): bool => str_contains($request->url(), '/device_dispenses?') && $request['based_on'] === $this->uuid);
    }

    public function test_dispense_of_another_request_is_not_shown(): void
    {
        $this->answer($this->resource(), [], ['*/device_dispenses/*' => Http::response(['data' => $this->dispense((string) Str::uuid())])]);

        $this->actionComponent(DeviceRequestDispenses::class)
            ->call('open', $this->uuid)
            ->call('showDetails', self::DISPENSE)
            ->assertSet('details', [])
            ->assertSee(__('referrals.messages.action_unavailable'));
    }

    public function test_request_without_dispenses_says_so(): void
    {
        $this->answer($this->resource(), [], ['*/device_dispenses*' => Http::response($this->eHealthBody([]))]);

        $this->actionComponent(DeviceRequestDispenses::class)
            ->call('open', $this->uuid)
            ->assertSet('showDispenses', false)
            ->assertSee(__('device-requests.labels.dispenses_empty'));
    }

    public function test_redemption_code_of_the_patient_is_neither_stored_nor_sent_to_the_browser(): void
    {
        $this->answer($this->resource(), $this->authentication(code: '4321'));

        $this->viewPage()->assertSet('phone', self::PHONE)->assertDontSee('4321')->assertSet('details.urgent', null);
        $this->sign('openRevocation');

        $this->assertStringNotContainsString('verification_code', (string) json_encode($this->record()->getAttributes()));
        $this->assertStringNotContainsString('verification_code', (string) json_encode($this->record()->ehealthLinks()->sole()->job->request_data));
        $this->assertArrayNotHasKey('urgent', $this->signedContent);
    }

    public function test_page_offers_the_actions_available_for_the_request(): void
    {
        $this->answer($this->resource(), $this->authentication());

        $this->viewPage()
            ->assertSee(__('device-requests.patient.actions.revoke'))
            ->assertSee(__('device-requests.patient.actions.mark_in_error'))
            ->assertSee(__('device-requests.patient.actions.dispenses'))
            ->assertSeeHtml("resend-device-request-sms")
            ->assertDontSeeHtml("'complete-device-request'");

        $this->answer($this->resource(['requester_legal_entity' => $this->deviceReference('legal_entity', (string) Str::uuid())]));
        $this->viewPage()
            ->assertDontSee(__('device-requests.patient.actions.revoke'))
            ->assertDontSee(__('device-requests.patient.actions.mark_in_error'));
    }

    public function test_page_shows_the_new_status_once_ehealth_processes_the_change(): void
    {
        $this->answer($this->resource());
        $page = $this->viewPage()->assertSet('isActionPending', false);
        $this->sign('openRevocation');

        $page->dispatch('device-request-updated')
            ->assertSet('isActionPending', true)
            ->assertDontSeeHtml("'revoke-device-request'");

        $this->processJob($this->record(), JobStatus::PROCESSED, $this->resource(['status' => 'revoked']));
        $this->answer($this->resource(['status' => 'revoked']));

        $page->call('checkAction')->assertSet('isActionPending', false)->assertSee(DeviceRequestStatus::REVOKED->label());
    }

    public function test_page_is_closed_and_the_actions_are_hidden_without_an_active_employee(): void
    {
        $this->answer($this->resource());
        $url = route('persons.device-requests.view', [$this->legalEntity, $this->person, $this->uuid]);
        $this->get($url)->assertOk()->assertSee(__('device-requests.patient.actions.revoke'));

        $this->employee->update(['is_active' => false]);

        $this->get($url)->assertNotFound();
        $this->assertFalse($this->user->can('revoke', DeviceRequestRequest::class));
        $this->assertFalse($this->user->can('viewDispenses', DeviceRequestRequest::class));
    }

    public function test_patient_of_the_actions_cannot_be_changed_by_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->actionComponent(DeviceRequestCancellation::class)->set('personId', $this->person->id + 1);
    }

    /**
     * @param  class-string<Component>  $class
     */
    protected function actionComponent(string $class): Testable
    {
        return Livewire::test($class, ['personId' => $this->person->id]);
    }

    protected function viewPage(): Testable
    {
        return Livewire::test(PatientDeviceRequestView::class, [
            'legalEntity' => $this->legalEntity, 'person' => $this->person, 'deviceRequest' => $this->uuid,
        ]);
    }

    protected function sign(string $open, string $explanation = 'Пояснення', string $reason = 'wrong'): Testable
    {
        return $this->actionComponent(DeviceRequestCancellation::class)
            ->call($open, $this->uuid)
            ->assertSet('showSignatureModal', true)
            ->set('form.statusReason', $reason)
            ->set('form.explanation', $explanation)
            ->set('form.knedp', 'provider')
            ->call('sign', base64_encode('container'), 'secret');
    }

    protected function resend(): Testable
    {
        return $this->actionComponent(DeviceRequestMemo::class)
            ->call('openSms', $this->uuid)
            ->assertSet('showSmsModal', true)
            ->set('form.isPhoneConfirmed', true)
            ->call('resendSms');
    }

    protected function processJob(DeviceRequestRequest $record, JobStatus $status, ?array $resource = null): void
    {
        RemoteEHealthLinksProcessing::finishSubmission(
            $record->ehealthLinks()->latest('id')->firstOrFail(),
            [
                'status' => $status->value,
                'status_code' => $status === JobStatus::PROCESSED ? 200 : 422,
                'response_data' => $status === JobStatus::PROCESSED ? new DeviceRequestDetails($resource ?? $this->resource()) : null,
            ],
            $this->user,
            $this->legalEntity,
        );
    }

    protected function record(): DeviceRequestRequest
    {
        return DeviceRequestRequest::whereUuid($this->uuid)->sole();
    }

    protected function storeRequest(): void
    {
        DeviceRequestRequest::create([
            'uuid' => $this->uuid, 'employee_id' => $this->employee->id, 'person_id' => $this->person->id,
            'status' => 'active', 'device_id' => '30221', 'quantity' => 100,
        ]);
    }

    /**
     * Device request issued by the current legal entity, as eHealth keeps it.
     *
     * @return array<string, mixed>
     */
    protected function resource(array $attributes = []): array
    {
        return array_filter($this->deviceRequestResource([
            'id' => $this->uuid,
            'subject' => $this->deviceReference('patient', $this->person->uuid),
            'requester' => $this->deviceReference('employee', $this->employee->uuid),
            'requester_legal_entity' => $this->deviceReference('legal_entity', $this->legalEntity->uuid),
            'based_on' => null,
            ...$attributes,
        ]), static fn(mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    protected function authentication(array $method = [], ?string $code = null): array
    {
        return array_filter([
            'authentication_method_current' => ['type' => 'OTP', 'phone_number' => self::PHONE, ...$method],
            'verification_code' => $code,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function dispense(string $deviceRequestUuid): array
    {
        return [
            'id' => self::DISPENSE,
            'status' => 'completed',
            'when_handed_over' => '2026-11-06',
            'based_on' => $this->deviceReference('device_request', $deviceRequestUuid),
            'details' => [['quantity' => ['value' => 5, 'system' => 'device_unit', 'code' => 'piece']]],
        ];
    }

    protected function answer(array $resource, array $urgent = [], array $answers = []): void
    {
        $this->fakeEHealth($answers + [
            '*/actions/*' => Http::response(['data' => [
                'status' => 'pending', 'links' => [['entity' => 'job', 'href' => '/jobs/synthetic-job']],
            ]], 202),
            '*/device_requests/*' => Http::response(array_filter(['data' => $resource, 'urgent' => $urgent])),
            '*/device_dispenses/*' => Http::response(['data' => $this->dispense($this->uuid)]),
            '*/device_dispenses*' => Http::response($this->eHealthBody([$this->dispense($this->uuid)])),
            '*' => Http::response($this->eHealthBody([])),
        ]);

        foreach ([DeviceRequestApi::class, DeviceDispenseApi::class] as $class) {
            $this->instance($class, $this->fakedDeviceApi($class));
        }
    }

    protected function sentActions(string $action): int
    {
        return Http::recorded(static fn(Request $request): bool => str_ends_with($request->url(), "/actions/$action"))->count();
    }

    protected function cacheReasons(): void
    {
        $this->cacheDictionary(BasicDictionary::KEY, [
            ...Cache::get(BasicDictionary::KEY),
            ...array_map(static fn(string $name): array => [
                'name' => $name,
                'values' => [['code' => 'wrong', 'description' => 'Помилка', 'is_active' => true]],
            ], ['device_request_revoke_reasons', 'device_request_mark_in_error_reasons']),
        ]);
        $this->cacheDictionary(MedicalProgramDictionary::KEY, array_map(
            static fn(array $program): array => [...$program, 'funding_source' => 'NHS'],
            Cache::get(MedicalProgramDictionary::KEY),
        ));
        $this->app->forgetInstance(DictionaryManager::class);
    }
}
