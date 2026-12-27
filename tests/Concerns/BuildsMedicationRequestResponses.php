<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Classes\eHealth\Api\Patient\PrescriptionApiBase;
use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestGetMany;
use App\Classes\eHealth\EHealthResponse;
use Illuminate\Support\Facades\Http;
use Mockery;

/**
 * Builds the documented eHealth responses with prescriptions and requests to issue them.
 */
trait BuildsMedicationRequestResponses
{
    /**
     * Prescription, or a request to issue it, as eHealth returns it.
     */
    protected function medicationRequestResource(array $attributes = []): array
    {
        return array_replace(json_decode(
            file_get_contents(base_path('tests/Fixtures/medication-request-sign-detail.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        ), $attributes);
    }

    /**
     * Response with a single resource that has passed the validation.
     */
    protected function medicationRequestDetails(array $resource): EHealthResponse
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->andReturn(new MedicationRequestDetails($resource));
        $response->shouldReceive('getData')->andReturn($resource);

        return $response;
    }

    /**
     * Response with a list of resources that has passed the validation.
     *
     * @param  list<array>  $resources
     */
    protected function medicationRequestList(array $resources): EHealthResponse
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->andReturn(new MedicationRequestGetMany($resources));

        return $response;
    }

    /**
     * Client answered by the stubs of Http::fake().
     *
     * @template TApi of PrescriptionApiBase
     *
     * @param  class-string<TApi>  $class
     * @return TApi
     */
    protected function fakedMedicationApi(string $class): PrescriptionApiBase
    {
        $factory = Http::getFacadeRoot();
        $api = new $class($factory);
        $api->stub((fn() => $this->stubCallbacks)->call($factory));

        return $api;
    }
}
