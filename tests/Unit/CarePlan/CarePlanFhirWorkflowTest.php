<?php

declare(strict_types=1);

namespace Tests\Unit\CarePlan;

use App\Livewire\CarePlan\CarePlanShow;
use ReflectionMethod;
use Tests\TestCase;

class CarePlanFhirWorkflowTest extends TestCase
{
    public function test_completion_does_not_require_signing_credentials_but_cancellation_does(): void
    {
        $component = new CarePlanShow();
        $rules = new ReflectionMethod($component, 'rulesForSigning');
        $requiresSignature = new ReflectionMethod($component, 'requiresDigitalSignature');
        $component->actionType = 'complete_activity';
        $this->assertSame('required|string', $rules->invoke($component)['statusReason']);
        $this->assertFalse($requiresSignature->invoke($component));
        $component->actionType = 'cancel_activity';
        $this->assertTrue($requiresSignature->invoke($component));
    }
}
