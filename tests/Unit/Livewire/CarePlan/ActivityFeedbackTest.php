<?php

declare(strict_types=1);

namespace Tests\Unit\Livewire\CarePlan;

use App\Enums\JobStatus;
use App\Livewire\CarePlan\Activity\Show\CarePlanActivityShow;
use App\Models\CarePlanActivity;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Livewire;
use Tests\TestCase;

class ActivityFeedbackTest extends TestCase
{
    public function test_referral_category_validation_uses_a_translated_field_name(): void
    {
        app()->setLocale('uk');
        $validator = Validator::make(['referralForm' => ['category' => '']], ['referralForm.category' => 'required']);

        $this->assertSame("Поле 'категорія направлення' є обов'язковим для заповнення.", $validator->errors()->first());
    }

    public function test_activity_completion_is_visible_once_for_each_activity_kind(): void
    {
        foreach (['service_request', 'medication_request', 'device_request'] as $kind) {
            ActivityFeedbackHarness::$states = ['activity-id' => $this->state(JobStatus::PROCESSED)];

            Livewire::test(ActivityFeedbackHarness::class, ['kind' => $kind])
                ->call('poll')->assertSee(__('care-plan.activity_signed'))
                ->assertNotDispatched('flashMessage')
                ->call('poll')->assertDontSee(__('care-plan.activity_signed'));
        }
    }

    public function test_referral_background_completion_shows_its_number_once(): void
    {
        ActivityFeedbackHarness::$states = ['referral-id' => $this->state(JobStatus::PROCESSED, 'ABCD-1234')];

        Livewire::test(ActivityFeedbackHarness::class, ['documentUuid' => 'referral-id'])
            ->call('poll')->assertSee(__('care-plan.referral_submission_confirmed'))->assertSee('ABCD-1234')
            ->call('poll')->assertDontSee('ABCD-1234');
    }

    public function test_background_failure_is_visible_once(): void
    {
        $state = $this->state(JobStatus::FAILED);
        $state['error'] = 'Відмова ЕСОЗ';
        ActivityFeedbackHarness::$states = ['activity-id' => $state];

        Livewire::test(ActivityFeedbackHarness::class)->call('poll')->assertSee('Відмова ЕСОЗ')
            ->call('poll')->assertDontSee('Відмова ЕСОЗ');
    }

    public function test_completion_before_redirect_replaces_waiting_message(): void
    {
        ActivityFeedbackHarness::$states = ['activity-id' => $this->state(JobStatus::PROCESSED)];

        Livewire::test(ActivityFeedbackHarness::class)->call('arriveAfterCompletion')
            ->assertSee(__('care-plan.activity_signed'))->assertDontSee(__('care-plan.submission_pending'))
            ->call('poll')->assertDontSee(__('care-plan.activity_signed'));
    }

    private function state(JobStatus $status, ?string $number = null): array
    {
        return ['id' => 15, 'status' => $status->value, 'number' => $number, 'error' => null, 'document' => 'Document'];
    }
}

class ActivityFeedbackHarness extends CarePlanActivityShow
{
    public static array $states = [];

    public string $testKind = 'service_request';

    public function mount($carePlan = null, $activity = null, string $kind = 'service_request', string $documentUuid = 'activity-id'): void
    {
        $this->testKind = $kind;
        $this->submissionStates = [$documentUuid => ['id' => 15, 'status' => JobStatus::PENDING->value]];
    }

    public function hydrate(): void
    {
    }

    #[Computed]
    public function activity(): CarePlanActivity
    {
        return (new CarePlanActivity())->forceFill(['id' => 85, 'uuid' => 'activity-id', 'kind' => $this->testKind, 'status' => 'scheduled']);
    }

    public function poll(): void
    {
        $this->refreshSubmissionStatus();
    }

    public function arriveAfterCompletion(): void
    {
        $this->submissionStates = [];
        Session::flash('info', __('care-plan.submission_pending'));
        $this->poll();
    }

    protected function refreshCarePlan(): void
    {
    }

    protected function loadSubmissionStates(): array
    {
        return self::$states;
    }

    protected function renderCarePlan()
    {
        return <<<'BLADE'
            <div>
                <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
            </div>
            BLADE;
    }
}
