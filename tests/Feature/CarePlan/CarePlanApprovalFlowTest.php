<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\Approval as ApprovalApi;
use App\Classes\eHealth\Api\Person as PersonApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\CarePlanStatus;
use App\Enums\JobStatus;
use App\Enums\MedicalEvents\ApprovalOperation;
use App\Enums\Person\AuthenticationMethod;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\CarePlan\CarePlanApprovals;
use App\Models\CarePlan;
use App\Models\EhealthLink;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository;
use App\Repositories\Repository as CoreRepository;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\Feature\Composition\UsesCompositionDictionaries;
use Tests\TestCase;

class CarePlanApprovalFlowTest extends TestCase
{
    use CompositionTestFixtures;
    use CreatesFhirCarePlans;
    use DatabaseTransactions;
    use UsesCompositionDictionaries;

    protected const string OTP_METHOD = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    protected const string OFFLINE_METHOD = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    protected const string REPRESENTATIVE_METHOD = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    protected const string REPRESENTATIVE = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    protected LegalEntity $legalEntity;

    protected Person $person;

    protected User $user;

    protected Employee $employee;

    protected MockInterface $approvalApi;

    protected MockInterface $personApi;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Notification::fake();
        Bus::fake();

        [
            'legalEntity' => $this->legalEntity,
            'person' => $this->person,
            'user' => $this->user,
            'employee' => $this->employee,
        ] = $this->compositionFixture(scopes: ['care_plan:read', 'care_plan:write', 'approval:read', 'approval:create', 'approval:cancel']);

        session()->put(config('ehealth.api.oauth.bearer_token'), 'synthetic-token');

        $this->approvalApi = $this->mock(ApprovalApi::class);
        $this->approvalApi->shouldReceive('withToken')->andReturnSelf();
        $this->personApi = $this->mock(PersonApi::class);
        $this->personApi->shouldReceive('getAuthMethods')->with($this->person->uuid)->andReturn($this->authMethods([
            ['id' => self::OTP_METHOD, 'type' => 'OTP', 'phone_number' => '+38099*****33'],
            ['id' => self::OFFLINE_METHOD, 'type' => 'OFFLINE'],
            ['id' => self::REPRESENTATIVE_METHOD, 'type' => 'THIRD_PERSON', 'value' => self::REPRESENTATIVE],
        ]))->byDefault();
    }

    public static function confirmationMethods(): array
    {
        return [
            'code' => [self::OTP_METHOD, ['type' => 'OTP', 'number' => '+38099*****33'], false],
            'documents' => [self::OFFLINE_METHOD, ['type' => 'OFFLINE'], true],
            'representative with a code' => [self::REPRESENTATIVE_METHOD, ['type' => 'THIRD_PERSON', 'number' => '+38099*****44'], false],
        ];
    }

    #[DataProvider('confirmationMethods')]
    public function test_created_approval_is_confirmed_with_the_selected_method(string $methodUuid, array $current, bool $isOffline): void
    {
        $plan = $this->plan();
        $uuid = (string) Str::uuid();
        $this->approvalApi->shouldReceive('createApproval')->once()
            ->with($this->person->uuid, $this->payload($plan, $methodUuid))
            ->andReturn($this->response('validateCreate', 201, $this->remote($plan, $uuid, ['authentication_method_current' => $current])));
        $this->approvalApi->shouldReceive('verify')->once()
            ->with($this->person->uuid, $uuid, $isOffline ? [] : ['code' => 1234])
            ->andReturn($this->response('validateVerification', 200, []));

        $component = $this->approvalsPage($plan)
            ->call('open')
            ->assertSet('showMethodSelectionModal', true)
            ->call('selectAuthMethod', $methodUuid)
            ->assertHasNoErrors()
            ->assertSet('showMethodSelectionModal', false)
            ->assertSet('showAuthModal', true)
            ->assertSet('approvalUuid', $uuid)
            ->call('verify')
            ->assertHasErrors($isOffline ? 'form.offlineAcknowledged' : 'form.verificationCode');

        $isOffline
            ? $component->assertDontSeeHtml('id="verificationCode"')->set('form.offlineAcknowledged', true)
            : $component->assertDontSeeHtml('id="offlineAcknowledged"')->set('form.verificationCode', '1234');

        $component->call('verify')
            ->assertHasNoErrors()
            ->assertSet('showAuthModal', false)
            ->assertDispatched('care-plan-approvals-changed')
            ->assertSee(__('care-plan.approval_verified'));

        $this->assertTrue($plan->fresh()->hasGrantedApprovalForEmployeeUuid($this->employee->uuid));
        $this->assertSame(JobStatus::PROCESSED->value, $plan->approvals()->sole()->latestAccessLink()->status);
    }

    public function test_representative_without_a_known_method_is_asked_the_way_the_representative_confirms(): void
    {
        $plan = $this->plan();
        $this->personApi->shouldReceive('getAuthMethods')->once()->with(self::REPRESENTATIVE)
            ->andReturn($this->authMethods([['id' => self::OFFLINE_METHOD, 'type' => 'OFFLINE']]));
        $this->approvalApi->shouldReceive('createApproval')->once()->andReturn($this->response(
            'validateCreate',
            201,
            $this->remote($plan, (string) Str::uuid(), ['authentication_method_current' => ['type' => 'THIRD_PERSON']]),
        ));

        $this->approvalsPage($plan)
            ->call('selectAuthMethod', self::REPRESENTATIVE_METHOD)
            ->assertSet('showAuthModal', true)
            ->assertSet('confirmationMethod.reference.type', 'OFFLINE')
            ->assertSeeHtml('id="offlineAcknowledged"');
    }

    public function test_method_the_patient_does_not_have_is_refused_before_the_request(): void
    {
        $plan = $this->plan();
        $this->approvalApi->shouldNotReceive('createApproval');

        $this->approvalsPage($plan)
            ->call('open')
            ->call('selectAuthMethod', (string) Str::uuid())
            ->assertHasErrors('form.authMethodUuid')
            ->assertSet('showMethodSelectionModal', true);

        $this->assertSame(0, $plan->approvals()->count());
    }

    public function test_employee_of_another_legal_entity_is_refused(): void
    {
        $plan = $this->plan();
        $stranger = $this->employee->replicate(['uuid']);
        $stranger->uuid = (string) Str::uuid();
        $stranger->legalEntityId = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'status' => 'ACTIVE', 'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $this->legalEntity->legalEntityTypeId, 'is_active' => true,
        ])->id;
        $stranger->save();
        $this->approvalApi->shouldNotReceive('createApproval');

        $this->approvalsPage($plan)
            ->assertSeeHtml('value="' . $this->employee->uuid . '"')
            ->assertDontSeeHtml('value="' . $stranger->uuid . '"')
            ->set('form.employeeUuid', $stranger->uuid)
            ->call('createApproval')
            ->assertHasErrors('form.employeeUuid');
    }

    public function test_queued_creation_is_followed_until_it_needs_the_code(): void
    {
        $plan = $this->plan();
        $uuid = (string) Str::uuid();
        $this->approvalApi->shouldReceive('createApproval')->once()->andReturn($this->accepted('validateCreate'));

        $component = $this->approvalsPage($plan)
            ->call('selectAuthMethod', self::OTP_METHOD)
            ->assertSet('showAuthModal', false)
            ->assertSeeHtml('wire:poll.2s="checkApprovalJobStatus"')
            ->call('checkApprovalJobStatus')
            ->assertSet('showAuthModal', false);

        $link = EhealthLink::findOrFail($component->get('requestLinkId'));
        $this->assertSame('/api/jobs/synthetic-job', $link->href);
        Bus::assertBatched(fn($batch): bool => $batch->options['legal_entity_id'] === $this->legalEntity->id
            && $batch->options['user']->is($this->user)
            && Crypt::decryptString($batch->options['token']) === 'synthetic-token');

        $this->finishJob($link, $this->remote($plan, $uuid));

        $component->call('checkApprovalJobStatus')
            ->assertSet('requestLinkId', null)
            ->assertSet('approvalUuid', $uuid)
            ->assertSet('showAuthModal', true);
        $this->assertSame($uuid, $plan->approvals()->sole()->uuid);
    }

    public function test_rejected_creation_is_explained_and_is_not_listed(): void
    {
        $plan = $this->plan();
        $this->approvalApi->shouldReceive('createApproval')->once()->andReturn($this->accepted('validateCreate'));
        $component = $this->approvalsPage($plan)->call('selectAuthMethod', self::OTP_METHOD);

        $this->finishJob(EhealthLink::findOrFail($component->get('requestLinkId')), [], 'failed', ['message' => 'Synthetic rejection']);

        $component->call('checkApprovalJobStatus')
            ->assertSet('requestLinkId', null)
            ->assertSee('Synthetic rejection')
            ->assertSee(__('care-plan.no_approvals_found'));
    }

    public static function failedRequests(): array
    {
        return [
            'refused' => [422, ['Synthetic refusal'], 'inactive'],
            'unavailable' => [503, ['Synthetic outage'], 'pending'],
            'no connection' => [null, [], 'pending'],
        ];
    }

    #[DataProvider('failedRequests')]
    public function test_failed_request_does_not_block_the_next_one(?int $status, array $messages, string $storedStatus): void
    {
        $plan = $this->plan();
        $this->approvalApi->shouldReceive('createApproval')->once()
            ->andThrow($status === null ? new EHealthConnectionException('Timeout') : $this->exception($status, $messages[0]));

        $this->approvalsPage($plan)->call('selectAuthMethod', self::OTP_METHOD)->assertSet('showAuthModal', false);

        $approval = $plan->approvals()->sole();
        $this->assertSame($storedStatus, $approval->status);
        $this->assertFalse($approval->isRequestPending());

        $this->approvalApi->shouldReceive('getApprovalDetails')->with($this->person->uuid, $approval->uuid)->andThrow($this->exception(404, 'Not found'));
        $this->approvalApi->shouldReceive('createApproval')->once()
            ->andReturn($this->response('validateCreate', 201, $this->remote($plan, (string) Str::uuid())));

        $this->approvalsPage($plan)->call('selectAuthMethod', self::OTP_METHOD)->assertSet('showAuthModal', true);
        $this->assertSame('inactive', $approval->fresh()->status);
    }

    public function test_request_in_progress_is_followed_instead_of_creating_another_one(): void
    {
        $plan = $this->plan();
        $link = $this->storedApproval($plan, ApprovalOperation::REQUEST);
        $this->approvalApi->shouldNotReceive('createApproval', 'getApprovalDetails');

        $this->approvalsPage($plan)->call('selectAuthMethod', self::OFFLINE_METHOD)->assertSet('requestLinkId', $link->id);

        $this->assertSame(1, $plan->approvals()->count());
    }

    public static function unconfirmedApprovals(): array
    {
        return [
            'same method' => [self::OTP_METHOD, true],
            'another method' => [self::OFFLINE_METHOD, false],
            'unknown method' => [null, false],
        ];
    }

    #[DataProvider('unconfirmedApprovals')]
    public function test_unconfirmed_approval_is_reused_only_with_the_same_method(?string $requestedWith, bool $isReused): void
    {
        $plan = $this->plan();
        $approval = $this->storedApproval($plan, ApprovalOperation::REQUEST, JobStatus::PROCESSED)->linkable;
        $approval->update(['authorize_with' => $requestedWith]);
        $this->approvalApi->shouldReceive('getApprovalDetails')->once()->with($this->person->uuid, $approval->uuid)
            ->andReturn($this->response('validateApproval', 200, $this->remote($plan, $approval->uuid)));
        $newUuid = (string) Str::uuid();
        $this->approvalApi->shouldReceive('createApproval')->times($isReused ? 0 : 1)
            ->andReturn($this->response('validateCreate', 201, $this->remote($plan, $newUuid)));

        $this->approvalsPage($plan)
            ->call('selectAuthMethod', self::OTP_METHOD)
            ->assertSet('approvalUuid', $isReused ? $approval->uuid : $newUuid);

        $this->assertSame($isReused ? 1 : 2, $plan->approvals()->count());
    }

    public function test_code_accepted_earlier_is_reconciled_by_reading_the_approval(): void
    {
        $plan = $this->plan();
        $approval = $this->confirming($plan);
        $this->approvalApi->shouldReceive('verify')->once()->andThrow($this->exception(409, 'Approval is already verified'));
        $this->approvalApi->shouldReceive('getApprovalDetails')->once()
            ->andReturn($this->response('validateApproval', 200, $this->remote($plan, $approval->uuid, ['is_verified' => true, 'status' => 'active'])));

        $this->verifying($plan, $approval)->assertHasNoErrors()->assertSet('showAuthModal', false);

        $this->assertTrue($approval->fresh()->grantsAccess());
    }

    public static function unconfirmedCodes(): array
    {
        return [
            'wrong code' => [422, 'Invalid verification code'],
            'conflict' => [409, 'Synthetic conflict'],
            'unavailable' => [500, 'Synthetic outage'],
        ];
    }

    #[DataProvider('unconfirmedCodes')]
    public function test_refused_code_keeps_the_modal_open_without_the_access(int $status, string $message): void
    {
        $plan = $this->plan();
        $approval = $this->confirming($plan);
        $this->approvalApi->shouldReceive('verify')->once()->andThrow($this->exception($status, $message));

        $this->verifying($plan, $approval)->assertHasErrors('form.verificationCode')->assertSet('showAuthModal', true);

        $this->assertFalse($approval->fresh()->grantsAccess());
    }

    public function test_confirmation_the_response_denies_does_not_grant_the_access(): void
    {
        $plan = $this->plan();
        $approval = $this->confirming($plan);
        $this->approvalApi->shouldReceive('verify')->once()
            ->andReturn($this->response('validateVerification', 200, $this->remote($plan, $approval->uuid)));

        $this->verifying($plan, $approval)
            ->assertHasErrors('form.verificationCode')
            ->assertSee(__('care-plan.approval_verify_error'))
            ->assertSet('showAuthModal', true);

        $this->assertFalse($approval->fresh()->grantsAccess());
    }

    public function test_approval_confirmed_elsewhere_opens_the_plan_without_a_code(): void
    {
        $plan = $this->plan();
        $approval = $this->storedApproval($plan, ApprovalOperation::REQUEST, JobStatus::PROCESSED)->linkable;
        $this->approvalApi->shouldReceive('getApprovalDetails')->once()
            ->andReturn($this->response('validateApproval', 200, $this->remote($plan, $approval->uuid, ['is_verified' => true, 'status' => 'active'])));

        $this->approvalsPage($plan)
            ->call('resumeApproval', $approval->uuid)
            ->assertSet('showAuthModal', false)
            ->assertSee(__('care-plan.approval_verified'));

        $this->assertTrue($plan->fresh()->hasGrantedApprovalForEmployeeUuid($this->employee->uuid));
    }

    public static function resumedMethods(): array
    {
        $method = ['id' => self::REPRESENTATIVE_METHOD, 'type' => 'THIRD_PERSON', 'value' => self::REPRESENTATIVE];

        return [
            'phone of a representative' => [['type' => 'THIRD_PERSON', 'number' => '+38099*****44'], [], 'OTP'],
            'registered method of a representative' => [
                ['type' => 'THIRD_PERSON'],
                [$method + ['reference' => ['type' => 'OTP', 'phone_number' => '+38099*****44']]],
                'OTP',
            ],
            'documents of a representative' => [
                ['type' => 'THIRD_PERSON'],
                [$method + ['reference' => ['type' => 'OFFLINE']]],
                'OFFLINE',
            ],
            'method the patient no longer has' => [['type' => 'THIRD_PERSON'], [['id' => self::OTP_METHOD, 'type' => 'OTP']], null],
        ];
    }

    #[DataProvider('resumedMethods')]
    public function test_resumed_approval_is_confirmed_the_way_ehealth_expects(array $current, array $methods, ?string $expected): void
    {
        $plan = $this->plan();
        $approval = $this->storedApproval($plan, ApprovalOperation::REQUEST, JobStatus::PROCESSED)->linkable;
        $approval->update(['authorize_with' => self::REPRESENTATIVE_METHOD]);
        $this->approvalApi->shouldReceive('getApprovalDetails')->once()
            ->andReturn($this->response('validateApproval', 200, $this->remote($plan, $approval->uuid, ['authentication_method_current' => $current])));
        $this->personApi->shouldReceive('getAuthMethods')->with($this->person->uuid)->andReturn($this->authMethods($methods));

        $component = $this->approvalsPage($plan)
            ->call('resumeApproval', $approval->uuid)
            ->assertSet('showAuthModal', $expected !== null);

        $expected === null
            ? $component->assertSee(__('care-plan.approval_result_unavailable'))
            : $this->assertSame($expected, AuthenticationMethod::confirmationMethod($component->get('confirmationMethod'))->value);
    }

    public function test_approval_missing_in_ehealth_is_no_longer_offered(): void
    {
        $plan = $this->plan();
        $approval = $this->confirming($plan);
        $this->approvalApi->shouldReceive('verify')->once()->andThrow($this->exception(404, 'Not found'));

        $this->verifying($plan, $approval)
            ->assertSet('showAuthModal', false)
            ->assertSee(__('care-plan.approval_expired_404'))
            ->assertSee(__('care-plan.no_approvals_found'));
    }

    public function test_code_is_sent_again_once(): void
    {
        $plan = $this->plan();
        $approval = $this->confirming($plan);
        $this->approvalApi->shouldReceive('resendSms')->once()->with($this->person->uuid, $approval->uuid)
            ->andReturn($this->accepted('validateCreate'));
        $this->approvalApi->shouldNotReceive('verify');

        $component = $this->approvalsPage($plan)
            ->call('resumeApproval', $approval->uuid)
            ->call('resendSms')
            ->assertSeeHtml('wire:poll.3s="checkSmsResendStatus"')
            ->call('verify')
            ->assertSee(__('care-plan.sms_resend_processing'));

        $this->finishJob(EhealthLink::findOrFail($component->get('smsLinkId')), []);

        $component->call('checkSmsResendStatus')
            ->assertSet('smsLinkId', null)
            ->assertSet('smsResent', true)
            ->call('resendSms')
            ->assertHasErrors('form.verificationCode');
        $this->assertFalse($approval->fresh()->isRequestPending());
    }

    public function test_failed_resend_can_be_repeated(): void
    {
        $plan = $this->plan();
        $approval = $this->confirming($plan);
        $this->approvalApi->shouldReceive('resendSms')->twice()->andThrow($this->exception(422, 'Synthetic refusal'));

        $this->approvalsPage($plan)
            ->call('resumeApproval', $approval->uuid)
            ->call('resendSms')->assertHasErrors('form.verificationCode')->assertSet('smsResent', false)
            ->call('resendSms');
    }

    public function test_queued_cancellation_is_followed_until_ehealth_finishes_it(): void
    {
        $plan = $this->plan();
        $approval = $this->storedApproval($plan, ApprovalOperation::REQUEST, JobStatus::PROCESSED)->linkable;
        Repository::approval()->markAsVerified($approval);
        $this->approvalApi->shouldReceive('cancelApproval')->once()->andReturn($this->accepted('validateCancellation'));

        $component = $this->approvalsPage($plan)->call('cancelApproval', $approval->uuid);
        $this->assertTrue($approval->fresh()->grantsAccess());

        $this->finishJob(EhealthLink::findOrFail($component->get('requestLinkId')), []);

        $component->call('checkApprovalJobStatus')->assertSee(__('care-plan.approval_cancelled'));
        $this->assertFalse($approval->fresh()->grantsAccess());
    }

    public function test_replaced_approval_is_requested_only_after_the_previous_one_is_cancelled(): void
    {
        $plan = $this->plan();
        $approval = $this->storedApproval($plan, ApprovalOperation::REQUEST, JobStatus::PROCESSED)->linkable;
        $newUuid = (string) Str::uuid();
        $this->approvalApi->shouldReceive('cancelApproval')->once()->andReturn($this->accepted('validateCancellation'));
        $this->approvalApi->shouldReceive('createApproval')->once()
            ->andReturn($this->response('validateCreate', 201, $this->remote($plan, $newUuid)));

        $component = $this->approvalsPage($plan)->call('recreateApproval', $approval->uuid);
        $this->assertSame(1, $plan->approvals()->count());

        $this->finishJob(EhealthLink::findOrFail($component->get('requestLinkId')), []);

        $component->call('checkApprovalJobStatus')->assertSet('approvalUuid', $newUuid)->assertSet('showAuthModal', true);
        $this->assertSame('terminated', $approval->fresh()->status);
    }

    public function test_access_to_an_inpatient_plan_is_requested_and_confirmed_in_the_queue(): void
    {
        $plan = $this->plan(['terms_of_service' => 'INPATIENT']);
        $uuid = (string) Str::uuid();
        $this->personApi->shouldNotReceive('getAuthMethods');
        $this->approvalApi->shouldReceive('createApproval')->once()
            ->with($this->person->uuid, $this->payload($plan))
            ->andReturn($this->response('validateCreate', 201, $this->remote($plan, $uuid)));
        $this->approvalApi->shouldReceive('verify')->once()->with($this->person->uuid, $uuid, [])
            ->andReturn($this->response('validateVerification', 200, []));

        $component = $this->approvalsPage($plan)
            ->assertSee(__('care-plan.approval_inpatient_no_sms'))
            ->call('open')
            ->assertSet('showMethodSelectionModal', false)
            ->assertSee(__('care-plan.inpatient_access_processing'));

        $this->job(EhealthLink::findOrFail($component->get('requestLinkId')))->handle();

        $component->call('checkApprovalJobStatus')->assertSee(__('care-plan.approval_inpatient_granted'));
        $this->assertTrue($plan->fresh()->hasGrantedApprovalForEmployeeUuid($this->employee->uuid));
    }

    public function test_retried_inpatient_job_only_confirms_the_created_approval(): void
    {
        $plan = $this->plan(['terms_of_service' => 'INPATIENT']);
        $uuid = (string) Str::uuid();
        $link = $this->storedApproval($plan, ApprovalOperation::INPATIENT_ACCESS);
        $this->approvalApi->shouldReceive('createApproval')->once()
            ->andReturn($this->response('validateCreate', 201, $this->remote($plan, $uuid)));
        $this->approvalApi->shouldReceive('verify')->once()->andThrow($this->exception(503, 'Synthetic outage'));

        try {
            $this->job($link)->handle();
            $this->fail('An unavailable confirmation must be retried.');
        } catch (EHealthResponseException $exception) {
            $this->assertSame(503, $exception->getCode());
        }

        $this->assertFalse($plan->approvals()->sole()->grantsAccess());
        $this->approvalApi->shouldReceive('verify')->once()->with($this->person->uuid, $uuid, [])
            ->andThrow($this->exception(409, 'Approval is already verified'));
        $this->approvalApi->shouldReceive('getApprovalDetails')->once()
            ->andReturn($this->response('validateApproval', 200, $this->remote($plan, $uuid, ['is_verified' => true])));

        $this->job($link->fresh())->handle();

        $this->assertTrue($plan->approvals()->sole()->grantsAccess());
        $this->assertSame(JobStatus::PROCESSED->value, $link->fresh()->status);
    }

    public function test_exhausted_inpatient_job_lets_the_user_try_again(): void
    {
        $plan = $this->plan(['terms_of_service' => 'INPATIENT']);
        $link = $this->storedApproval($plan, ApprovalOperation::INPATIENT_ACCESS);

        $this->job($link)->failed($this->exception(503, 'Synthetic outage'));

        $this->assertSame(JobStatus::FAILED, $link->linkable->fresh()->inpatientAccessStatus());
        $this->approvalsPage($plan)
            ->assertSet('requestLinkId', null)
            ->assertSee(__('care-plan.inpatient_access_failed'));
    }

    public function test_registered_inpatient_plan_requests_the_access_of_its_author(): void
    {
        $plan = $this->plan(['terms_of_service' => 'INPATIENT', 'status' => CarePlanStatus::DRAFT->value]);
        $submission = RemoteEHealthLinksProcessing::startSubmission($plan, [
            'changes' => ['status' => 'new'],
            'resource' => [...CoreRepository::carePlan()->getResource($plan), 'status' => 'draft'],
            'operationContext' => [],
        ]);

        RemoteEHealthLinksProcessing::finishSubmission($submission, ['status' => 'processed'], $this->user, $this->legalEntity, 'synthetic-token');

        $approval = $plan->approvals()->sole();
        $this->assertSame($this->employee->uuid, $approval->grantedTo->value);
        $this->assertSame(JobStatus::PENDING, $approval->inpatientAccessStatus());
        Bus::assertBatchCount(1);
        $this->approvalsPage($plan)->assertSet('requestLinkId', $approval->latestAccessLink()->id);
    }

    public static function unavailablePlans(): array
    {
        return [
            'draft' => [['status' => 'draft']],
            'not imported' => [['details_synced_at' => null]],
            'closed' => [['status' => 'completed']],
        ];
    }

    #[DataProvider('unavailablePlans')]
    public function test_plan_that_can_not_have_new_approvals_is_refused(array $attributes): void
    {
        $plan = $this->plan();
        $plan->forceFill($attributes)->save();
        $this->approvalApi->shouldNotReceive('createApproval', 'verify');

        $this->approvalsPage($plan)->call('open')->call('createApproval')->call('verify')->assertSet('showAuthModal', false);

        $this->assertSame(0, $plan->approvals()->count());
    }

    public function test_user_without_the_scope_can_not_request_an_approval(): void
    {
        $plan = $this->plan();
        $this->user->revokePermissionTo('care_plan:write');
        $this->user->unsetRelation('permissions');
        $this->approvalApi->shouldNotReceive('createApproval', 'verify');
        $this->personApi->shouldNotReceive('getAuthMethods');

        $this->approvalsPage($plan)->call('open')->assertSee(__('care-plan.approval_access_denied'))->call('createApproval');

        $this->assertSame(0, $plan->approvals()->count());
    }

    public function test_plan_of_another_organization_is_opened_for_reading_only(): void
    {
        $plan = $this->plan();
        $this->assertTrue($plan->isManagedBy($this->legalEntity));

        $plan->managingOrganization()->associate(Identifier::create(['value' => (string) Str::uuid()]));

        $this->assertFalse($plan->isManagedBy($this->legalEntity));
        $this->assertFalse($plan->isInpatientOf($this->legalEntity));
    }

    protected function plan(array $attributes = []): CarePlan
    {
        $plan = $this->createFhirCarePlan([
            'person_id' => $this->person->id,
            'legal_entity_id' => $this->legalEntity->id,
            'author_id' => $this->employee->id,
            'status' => CarePlanStatus::PENDING->value,
            ...$attributes,
        ]);

        return $plan->fresh();
    }

    protected function approvalsPage(CarePlan $plan): Testable
    {
        return Livewire::test(CarePlanApprovals::class, ['carePlan' => $plan->fresh()]);
    }

    protected function storedApproval(CarePlan $plan, ApprovalOperation $operation, JobStatus $status = JobStatus::PENDING): EhealthLink
    {
        $approval = $plan->approvals()->create([
            'uuid' => (string) Str::uuid(),
            'granted_to_id' => Identifier::create(['value' => $this->employee->uuid])->id,
            'granted_to_type' => 'employee',
            'access_level' => Approval::ACCESS_WRITE,
            'authorize_with' => $operation->isInpatient() ? null : self::OTP_METHOD,
            'status' => 'pending',
            'is_verified' => false,
            'expires_at' => $status === JobStatus::PROCESSED ? now()->addDay() : null,
        ]);
        $link = Repository::approval()->startOperation($approval, $operation);
        $link->update(['status' => $status->value]);

        return $link;
    }

    protected function confirming(CarePlan $plan): Approval
    {
        $approval = $this->storedApproval($plan, ApprovalOperation::REQUEST, JobStatus::PROCESSED)->linkable;
        $this->approvalApi->shouldReceive('getApprovalDetails')->once()->ordered()
            ->andReturn($this->response('validateApproval', 200, $this->remote($plan, $approval->uuid)));

        return $approval;
    }

    protected function verifying(CarePlan $plan, Approval $approval): Testable
    {
        return $this->approvalsPage($plan)
            ->call('resumeApproval', $approval->uuid)
            ->assertSet('showAuthModal', true)
            ->set('form.verificationCode', '1234')
            ->call('verify');
    }

    protected function job(EhealthLink $link): RemoteEHealthLinksProcessing
    {
        $job = new RemoteEHealthLinksProcessing($link, $this->legalEntity, standalone: true);
        [$job] = $job->withFakeBatch(options: ['token' => Crypt::encryptString('synthetic-token'), 'user' => $this->user]);
        $job->user = $this->user;

        return $job->withFakeQueueInteractions();
    }

    protected function finishJob(EhealthLink $link, array $result, string $status = 'processed', ?array $error = null): void
    {
        $response = new EHealthResponse(new Response(200, [], '{}'), static fn(): array => array_filter([
            'status' => $status, 'status_code' => $status === 'processed' ? 200 : 422, 'response_data' => $result, 'error' => $error,
        ]));
        $job = $this->job($link);
        new ReflectionMethod($job, 'processResponse')->invoke($job, $response);
    }

    protected function payload(CarePlan $plan, ?string $methodUuid = null): array
    {
        return array_filter([
            'resources' => [$this->reference('care_plan', $plan->uuid)],
            'granted_to' => $this->reference('employee', $this->employee->uuid),
            'access_level' => 'write',
            'authorize_with' => $methodUuid,
        ]);
    }

    protected function remote(CarePlan $plan, string $uuid, array $attributes = []): array
    {
        return [
            'id' => $uuid,
            'status' => 'new',
            'is_verified' => false,
            'access_level' => 'write',
            'expires_at' => now()->addYear()->toIso8601String(),
            'granted_to' => $this->reference('employee', $this->employee->uuid),
            'created_by' => $this->reference('employee', $this->employee->uuid),
            'granted_resources' => [$this->reference('care_plan', $plan->uuid)],
            'granted_resource_types' => [],
            'authentication_method_current' => ['type' => 'OTP', 'number' => '+38099*****33'],
            ...$attributes,
        ];
    }

    protected function reference(string $type, string $uuid): array
    {
        return ['identifier' => ['type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $type]]], 'value' => $uuid]];
    }

    protected function accepted(string $validator): EHealthResponse
    {
        return $this->response($validator, 202, ['status' => 'pending', 'links' => [['entity' => 'job', 'href' => '/api/jobs/synthetic-job']]]);
    }

    protected function response(string $validator, int $status, array $data): EHealthResponse
    {
        return new EHealthResponse(
            new Response($status, [], json_encode(['data' => $data], JSON_THROW_ON_ERROR)),
            new ReflectionMethod(ApprovalApi::class, $validator)->getClosure(new ApprovalApi()),
        );
    }

    protected function authMethods(array $methods): EHealthResponse
    {
        return new EHealthResponse(
            new Response(200, [], json_encode(['data' => $methods], JSON_THROW_ON_ERROR)),
            new ReflectionMethod(PersonApi::class, 'validateAuthMethods')->getClosure(new PersonApi()),
        );
    }

    protected function exception(int $status, string $message): EHealthResponseException
    {
        return new EHealthResponseException(new HttpResponse(new Response($status, [], json_encode(['error' => ['message' => $message]], JSON_THROW_ON_ERROR))));
    }
}
