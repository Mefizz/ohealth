<?php

declare(strict_types=1);

namespace App\Livewire\Referral\Forms;

use Illuminate\Support\Facades\Validator;
use Livewire\Form;

class ServiceRequestForm extends Form
{
    public static function buildCreateContent(array $resource): array
    {
        Validator::make($resource, ['id' => ['required', 'uuid'], 'code.identifier.value' => ['required'], 'requesterEmployee.identifier.value' => ['required', 'uuid'], 'requesterLegalEntity.identifier.value' => ['required', 'uuid']])->validate();

        return \App\Services\MedicalEvents\Fhir::serviceRequest()->createContent($resource);
    }
}
