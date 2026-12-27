<?php

declare(strict_types=1);

namespace Tests\Unit\Services\MedicalEvents;

use App\Classes\eHealth\Api\Patient\DeviceRequest;
use App\Services\MedicalEvents\DeviceRequestLifecycleService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeviceRequestPrescribingTest extends TestCase
{
    public function test_fresh_medical_program_details_use_mis_credentials_without_changing_user_token(): void
    {
        $programId = (string) \Illuminate\Support\Str::uuid();
        config(['ehealth.api.domain' => 'https://ehealth.example', 'ehealth.api.mis_token' => 'mis-token',
            'ehealth.api.mis_api_key' => 'mis-api-key', 'ehealth.api.oauth.bearer_token' => 'userBearer']);
        session()->put('userBearer', 'doctor-token');
        Http::fake(['*' => Http::response(['data' => ['id' => $programId, 'type' => 'DEVICE', 'is_active' => true]], 200)]);
        $factory = Http::getFacadeRoot();
        $api = new \App\Classes\eHealth\Api\MedicalProgram($factory);
        $api->stub((function () {
            return $this->stubCallbacks;
        })->call($factory));
        $api->preventStrayRequests();
        $this->instance(\App\Classes\eHealth\Api\MedicalProgram::class, $api);
        $program = app(DeviceRequestLifecycleService::class)->program($programId);
        $this->assertSame($programId, $program['id']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ehealth.example/api/medical_programs/'.$programId
            && $request->hasHeader('Authorization', 'Bearer mis-token') && $request->hasHeader('API-key', 'mis-api-key'));
        $this->assertSame('doctor-token', session('userBearer'));
    }

    public function test_request_with_quantity_cannot_be_manually_completed(): void
    {
        $this->expectException(ValidationException::class);
        app(DeviceRequestLifecycleService::class)->assertTransition(['status' => 'active', 'quantity' => ['value' => 50]], 'complete');
    }

    public function test_request_without_quantity_can_be_completed(): void
    {
        app(DeviceRequestLifecycleService::class)->assertTransition(['status' => 'active'], 'complete');
        $this->addToAssertionCount(1);
    }

    public function test_revoked_request_cannot_be_revoked_again(): void
    {
        $this->expectException(ValidationException::class);
        app(DeviceRequestLifecycleService::class)->assertTransition(['status' => 'revoked'], 'revoke');
    }

    public function test_device_actions_use_patient_context_and_patch_contract(): void
    {
        config(['ehealth.api.domain' => 'https://ehealth.example']);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['data' => ['status' => 'completed']], 200)]);
        $factory = Http::getFacadeRoot();
        $api = new DeviceRequest($factory);
        $api->stub((function () {
            return $this->stubCallbacks;
        })->call($factory));
        $api->preventStrayRequests();
        $api->complete('patient', 'request');
        $api->revoke('patient', 'request', ['signed_data' => 'PKCS7']);
        $api->markInError('patient', 'request', ['signed_data' => 'PKCS7']);
        $api->resendSms('patient', 'request');
        Http::assertSentCount(4);
        foreach (['complete', 'revoke', 'mark_in_error', 'resend'] as $action) {
            Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request->url() === 'https://ehealth.example/api/patients/patient/device_requests/request/actions/'.$action);
        }
    }
}
