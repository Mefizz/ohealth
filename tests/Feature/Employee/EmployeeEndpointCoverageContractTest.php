<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Auth;
use App\Classes\eHealth\Api\Employee;
use App\Classes\eHealth\Api\EmployeeRequest;
use App\Classes\eHealth\Api\Party;
use App\Classes\eHealth\EHealth;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Response contracts of the employee, employee request, party and OAuth operations covered by the eHealth clients.
 */
class EmployeeEndpointCoverageContractTest extends TestCase
{
    protected const string EMPLOYEE_ID = '0d7b5b9f-1f53-4c1c-9a8e-0b6d4b5a3c21';

    protected const string PARTY_ID = 'b4a3e6a0-4f3c-4d52-9f5c-7c1d8e2f6a10';

    protected const string DIVISION_ID = 'c2f1d0e9-8b7a-4c6d-9e5f-1a2b3c4d5e6f';

    protected const string LEGAL_ENTITY_ID = 'e1d2c3b4-a5f6-4e7d-8c9b-0a1b2c3d4e5f';

    protected function setUp(): void
    {
        parent::setUp();

        config(['ehealth.api.domain' => 'https://ehealth.example.test']);
    }

    public function test_short_details_are_returned_with_uuid_names(): void
    {
        $this->fakeData([
            'id' => self::EMPLOYEE_ID,
            'position' => 'P1',
            'party' => ['id' => self::PARTY_ID, 'first_name' => 'Олена', 'last_name' => 'Коваль'],
        ]);

        $data = EHealth::employee()->getShortDetails(self::EMPLOYEE_ID)->validate();

        $this->assertSame(self::EMPLOYEE_ID, $data['uuid']);
        $this->assertSame(self::PARTY_ID, $data['party']['uuid']);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/employees/' . self::EMPLOYEE_ID . '/short'));
    }

    public function test_short_details_without_position_are_rejected(): void
    {
        $this->fakeData([
            'id' => self::EMPLOYEE_ID,
            'party' => ['id' => self::PARTY_ID, 'first_name' => 'Олена', 'last_name' => 'Коваль'],
        ]);

        $this->expectException(ValidationException::class);

        EHealth::employee()->getShortDetails(self::EMPLOYEE_ID)->validate();
    }

    public function test_search_item_with_unknown_legal_entity_status_is_rejected(): void
    {
        $this->fakeData([[
            'id' => self::EMPLOYEE_ID,
            'division' => ['id' => self::DIVISION_ID, 'name' => 'Амбулаторія'],
            'legal_entity' => ['id' => self::LEGAL_ENTITY_ID, 'name' => 'Заклад', 'status' => 'UNKNOWN'],
        ]]);

        $this->expectException(ValidationException::class);

        EHealth::employee()->search(['division_id' => self::DIVISION_ID])->validate();
    }

    public function test_search_details_speciality_without_officio_flag_is_rejected(): void
    {
        $this->fakeData([
            'id' => self::EMPLOYEE_ID,
            'position' => 'P1',
            'employee_type' => 'DOCTOR',
            'party' => [
                'id' => self::PARTY_ID,
                'first_name' => 'Олена',
                'last_name' => 'Коваль',
                'second_name' => 'Іванівна',
                'is_available' => true,
                'minfin_validation_status' => 'VERIFIED',
                'educations' => [],
                'specialities' => [[
                    'speciality' => 'THERAPIST',
                    'level' => 'FIRST',
                    'qualification_type' => 'AWARDING',
                    'attestation_name' => 'Комісія',
                    'attestation_date' => '2020-01-01',
                    'certificate_number' => 'AB123',
                ]],
            ],
            'division' => [
                'id' => self::DIVISION_ID,
                'name' => 'Амбулаторія',
                'type' => 'CLINIC',
                'addresses' => ['country' => 'UA'],
            ],
            'legal_entity' => ['id' => self::LEGAL_ENTITY_ID, 'name' => 'Заклад', 'status' => 'ACTIVE'],
        ]);

        $this->expectException(ValidationException::class);

        EHealth::employee()->searchDetails(self::EMPLOYEE_ID)->validate();
    }

    public function test_approve_posts_the_documented_action_path(): void
    {
        $this->fakeData([]);

        $this->assertSame([], EHealth::employeeRequest()->approve(self::EMPLOYEE_ID)->validate());

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/employee_requests/' . self::EMPLOYEE_ID . '/actions/approve')
            && !str_contains($request->url(), '/api/'));
    }

    public function test_reject_response_without_data_is_rejected(): void
    {
        $this->fakeResponse(['meta' => ['code' => 200]]);

        $this->expectException(ValidationException::class);

        EHealth::employeeRequest()->reject(self::EMPLOYEE_ID)->validate();
    }

    public function test_declaration_count_with_negative_count_is_rejected(): void
    {
        $this->fakeData([['id' => self::PARTY_ID, 'declaration_count' => -1]]);

        $this->expectException(ValidationException::class);

        EHealth::party()->getDeclarationCount([self::PARTY_ID])->validate();
    }

    public function test_party_search_employee_without_healthcare_services_is_rejected(): void
    {
        $this->fakeData([[
            'id' => self::PARTY_ID,
            'first_name' => 'Олена',
            'last_name' => 'Коваль',
            'second_name' => 'Іванівна',
            'is_available' => true,
            'minfin_validation_status' => 'VERIFIED',
            'educations' => [],
            'specialities' => [],
            'employees' => [['id' => self::EMPLOYEE_ID, 'position' => 'P1', 'employee_type' => 'DOCTOR']],
        ]]);

        $this->expectException(ValidationException::class);

        EHealth::party()->search(['minfin_validation_status' => 'VERIFIED'])->validate();
    }

    public function test_code_grant_token_without_client_id_is_rejected(): void
    {
        $this->fakeData([
            'id' => '3ff33ced-69dc-415a-b231-c6446898335a',
            'name' => 'access_token',
            'value' => 'token',
            'user_id' => self::PARTY_ID,
            'expires_at' => 1_900_000_000,
            'details' => ['scope' => 'employee:read'],
        ]);

        $this->expectException(ValidationException::class);

        EHealth::auth()->exchangeCodeGrant('code', self::LEGAL_ENTITY_ID, 'secret', 'employee:read')->validate();
    }

    public function test_code_grant_is_sent_without_the_previous_bearer_token(): void
    {
        session()->put(config('ehealth.api.oauth.bearer_token'), 'previous-session-token');
        $this->fakeData([
            'id' => '3ff33ced-69dc-415a-b231-c6446898335a',
            'name' => 'access_token',
            'value' => 'token',
            'user_id' => self::PARTY_ID,
            'expires_at' => 1_900_000_000,
            'details' => ['client_id' => self::LEGAL_ENTITY_ID, 'scope' => 'employee:read', 'refresh_token' => 'refresh'],
        ]);

        $data = EHealth::auth()->exchangeCodeGrant('code', self::LEGAL_ENTITY_ID, 'secret', 'employee:read')->validate();

        $this->assertSame('refresh', $data['details']['refresh_token']);
        Http::assertSent(fn ($request): bool => !$request->hasHeader('Authorization')
            && $request['token']['grant_type'] === 'authorization_code');
    }

    public function test_user_details_with_invalid_id_are_rejected(): void
    {
        $this->fakeData([
            'id' => 'not-a-uuid',
            'email' => 'user@example.test',
            'is_blocked' => false,
            'inserted_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-01T00:00:00Z',
        ]);

        $this->expectException(ValidationException::class);

        EHealth::auth()->getUserDetails()->validate();
    }

    /**
     * Fakes every eHealth request with the given response data.
     *
     * @param  array  $data  Value of the response data key.
     */
    protected function fakeData(array $data): void
    {
        $this->fakeResponse(['meta' => ['code' => 200], 'data' => $data]);
    }

    /**
     * Fakes every eHealth request with the given response body and binds the clients to the faked HTTP factory.
     *
     * @param  array  $body  Response body.
     */
    protected function fakeResponse(array $body): void
    {
        Http::fake(['*' => Http::response($body)]);

        $factory = Http::getFacadeRoot();
        $callbacks = (function () {
            return $this->stubCallbacks;
        })->call($factory);

        foreach ([Employee::class, EmployeeRequest::class, Party::class, Auth::class] as $client) {
            $this->app->bind($client, function () use ($client, $factory, $callbacks) {
                $api = new $client($factory);
                $api->stub($callbacks);
                $api->preventStrayRequests();

                return $api;
            });
        }
    }
}
