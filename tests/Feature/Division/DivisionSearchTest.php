<?php

declare(strict_types=1);

namespace Tests\Feature\Division;

use App\Classes\eHealth\Api\Division;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DivisionSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['ehealth.api.domain' => 'https://ehealth.invalid', 'ehealth.api.api_key' => 'test', 'ehealth.api.token' => 'test']);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'source-facility-token');
    }

    public function test_divisions_of_another_legal_entity_are_requested_from_the_public_registry(): void
    {
        $legalEntityUuid = (string) Str::uuid();
        $divisionUuid = (string) Str::uuid();
        $requests = [];
        $api = $this->api(['data' => [[
            'id' => $divisionUuid,
            'name' => 'Destination clinic',
            'type' => 'CLINIC',
            'legal_entity' => ['name' => 'Destination facility'],
            'healthcare_services' => [],
        ]]], $requests);

        $divisions = $api->search($legalEntityUuid)->validate();

        $this->assertSame([['uuid' => $divisionUuid, 'name' => 'Destination clinic', 'type' => 'CLINIC']], $divisions->all());
        $this->assertCount(1, $requests);
        parse_str((string) parse_url($requests[0]->url(), PHP_URL_QUERY), $query);
        $this->assertSame('/reports/stats/divisions', parse_url($requests[0]->url(), PHP_URL_PATH));
        $this->assertSame(['legal_entity_id' => $legalEntityUuid, 'page' => '1', 'page_size' => '100'], $query);
        $this->assertTrue($requests[0]->hasHeader('Authorization', 'Bearer source-facility-token'));
    }

    public function test_empty_result_is_valid(): void
    {
        $this->assertTrue($this->api(['data' => []])->search((string) Str::uuid())->validate()->isEmpty());
    }

    #[DataProvider('malformedResponses')]
    public function test_malformed_response_is_rejected(array $data): void
    {
        $this->expectException(ValidationException::class);

        $this->api(['data' => $data])->search((string) Str::uuid())->validate();
    }

    public static function malformedResponses(): array
    {
        $division = ['id' => '70a9e15b-b71b-4caf-8f2e-ff247e8a5600', 'name' => 'Clinic', 'type' => 'CLINIC'];

        return [
            'not a list' => [['entries' => [$division]]],
            'identifier is not a UUID' => [[['id' => 'division'] + $division]],
            'no name' => [[array_diff_key($division, ['name' => true])]],
            'no type' => [[array_diff_key($division, ['type' => true])]],
        ];
    }

    /**
     * Client answering every request with the given body.
     *
     * @param  array  $body
     * @param  list<Request>  $requests  Requests sent by the client
     */
    protected function api(array $body, array &$requests = []): Division
    {
        $api = new Division();
        $api->preventStrayRequests();
        $api->stub(function (Request $request) use ($body, &$requests) {
            $requests[] = $request;

            return Http::response($body);
        });

        return $api;
    }
}
