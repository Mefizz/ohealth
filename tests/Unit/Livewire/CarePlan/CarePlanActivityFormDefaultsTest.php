<?php

declare(strict_types=1);

namespace Tests\Unit\Livewire\CarePlan;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CarePlanActivityFormDefaultsTest extends TestCase
{
    #[Test]
    public function activity_drawers_bind_expected_result_to_goal(): void
    {
        $blade = file_get_contents(resource_path('views/livewire/care-plan/activity/parts/draft-additional.blade.php'));

        $this->assertStringContainsString('wire:model="form.goal"', $blade);

        foreach (['service', 'medication', 'device'] as $kind) {
            $this->assertStringContainsString(
                'care-plan.activity.parts.draft-additional',
                file_get_contents(resource_path("views/livewire/care-plan/activity/care-plan-$kind-activity.blade.php")),
            );
        }
    }
}
