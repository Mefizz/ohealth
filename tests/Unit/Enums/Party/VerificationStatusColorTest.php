<?php

declare(strict_types=1);

namespace Tests\Unit\Enums\Party;

use App\Enums\Party\VerificationStatus;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class VerificationStatusColorTest extends TestCase
{
    #[Test]
    public function color_matches_party_verify_badge_palette(): void
    {
        $this->assertSame('badge-green', VerificationStatus::VERIFIED->color());
        $this->assertSame('badge-yellow', VerificationStatus::VERIFICATION_NEEDED->color());
        $this->assertSame('badge-red', VerificationStatus::NOT_VERIFIED->color());
        $this->assertSame('badge-dark', VerificationStatus::VERIFICATION_NOT_NEEDED->color());
    }

    #[Test]
    public function employee_index_does_not_show_party_verification_statuses(): void
    {
        $blade = file_get_contents(resource_path('views/livewire/employee/employee-index.blade.php'));

        $this->assertNotFalse($blade);
        $this->assertStringNotContainsString('VerificationStatus', $blade);
        $this->assertStringNotContainsString('VerificationDirection', $blade);
        $this->assertStringNotContainsString('filter.verification_status', $blade);
    }
}
