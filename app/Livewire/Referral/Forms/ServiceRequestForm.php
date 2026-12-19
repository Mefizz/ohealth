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

    public static function buildStatusContent(array $snapshot, array|string $reason, string $explanatoryLetter, ?string $reasonSystem = null): array
    {
        if (is_string($reason)) {
            Validator::make(['code' => $reason, 'system' => $reasonSystem], ['code' => ['required', 'string'], 'system' => ['required', 'string']])->validate();
            $reason = \App\Services\MedicalEvents\FhirResource::make()->coding($reasonSystem, $reason)->toCodeableConcept();
        }
        Validator::make(['snapshot' => $snapshot, 'reason' => $reason, 'letter' => trim($explanatoryLetter)], [
            'snapshot.id' => ['required', 'uuid'], 'reason.coding' => ['required', 'array', 'min:1'],
            'reason.coding.*.system' => ['required', 'string'], 'reason.coding.*.code' => ['required', 'string'],
            'letter' => ['required', 'string'],
        ])->validate();
        $snapshot['status_reason'] = $reason;
        $snapshot['explanatory_letter'] = $explanatoryLetter;

        return $snapshot;
    }

    public static function buildSignedEnvelope(array $payload): array
    {
        Validator::make($payload, ['signed_data' => ['required', 'string']])->validate();

        return ['signed_data' => $payload['signed_data'], 'signed_data_encoding' => 'base64'];
    }
}
