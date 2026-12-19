<?php

declare(strict_types=1);

namespace Tests\Unit\Services\MedicalEvents;

use App\Livewire\ServiceRequest\ServiceRequestMemo;
use ReflectionMethod;
use Tests\TestCase;

class ReferralPrintoutCode128Test extends TestCase
{
    public function test_barcode_of_the_requisition_is_a_png_image(): void
    {
        $barcode = new ReflectionMethod(ServiceRequestMemo::class, 'barcode')
            ->invoke(new ServiceRequestMemo(), 'AB12-CD34-EF56-GH78');

        $this->assertStringStartsWith("\x89PNG", base64_decode($barcode, true));
    }
}
