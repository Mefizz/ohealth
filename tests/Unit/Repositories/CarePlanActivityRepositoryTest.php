<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use App\Classes\eHealth\Api\CarePlanActivity as ActivityApi;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Classes\eHealth\EHealthResponse;
use GuzzleHttp\Psr7\Response;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsCarePlanResponses;
use Tests\TestCase;

/** Contract scenarios retained after moving payload construction out of repositories. */
class CarePlanActivityRepositoryTest extends TestCase
{
    use BuildsCarePlanResponses;

    public function test_response_with_an_author_object_instead_of_the_documented_list_is_rejected(): void
    {
        $raw = $this->activityResponseData($this->fixture());
        $raw['author'] = $raw['author'][0];
        $api = new class extends ActivityApi
        {
            public function details(EHealthResponse $response): CarePlanActivityDetails
            {
                return $this->validateResponse($response);
            }
        };
        $this->expectException(ValidationException::class);

        $api->details(new EHealthResponse(new Response(200, [], json_encode(['data' => $raw], JSON_THROW_ON_ERROR))));
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/activity.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
