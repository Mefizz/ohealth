<?php

declare(strict_types=1);

namespace Tests\Unit\Employee;

use App\Events\EHealthUserLogin;
use App\Listeners\eHealth\EmployeePendingEditApply;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmployeePendingEditApplyTest extends TestCase
{
    #[Test]
    public function skips_sync_when_login_scopes_lack_employee_request_read(): void
    {
        $listener = Mockery::mock(EmployeePendingEditApply::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $listener->shouldNotReceive('syncPendingRequest');

        $user = Mockery::mock(User::class)->makePartial();
        $user->id = 10;
        $user->email = 'owner@example.com';

        $legalEntity = new LegalEntity();
        $legalEntity->id = 1;

        $event = new EHealthUserLogin(
            $user,
            $legalEntity,
            (string) Str::uuid(),
            ['employee:read']
        );

        $listener->handle($event);
    }
}
