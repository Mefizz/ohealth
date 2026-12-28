<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationGetMany;
use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Core\Arr;
use App\Enums\ProgramQualificationStatus;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Str;

/**
 * Validated eHealth responses of service requests built from the synthetic resources of the tests.
 */
trait BuildsServiceRequestResponses
{
    /**
     * Synthetic service request with the keys of the eHealth API and the required fields the resource does not have.
     *
     * @param  array  $resource
     * @param  string|null  $patientUuid  Patient of the service request when the resource has none
     * @return array
     */
    protected function serviceRequestResponseData(array $resource, ?string $patientUuid = null): array
    {
        return Arr::toSnakeCase($resource) + [
            'requisition' => '0000-0000-0000-0000',
            'subject' => ['identifier' => [
                'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'patient']]],
                'value' => $patientUuid ?? (string) Str::uuid(),
            ]],
            'status_history' => [],
        ];
    }

    /**
     * Validated details of the synthetic service request. A patient given only by UUID gets the type validation requires.
     *
     * @param  array  $resource
     * @return ServiceRequestDetails
     */
    protected function serviceRequestDetails(array $resource): ServiceRequestDetails
    {
        $resource = Arr::toSnakeCase($resource);

        if (isset($resource['subject'])) {
            data_fill($resource, 'subject.identifier.type', ['coding' => [['system' => 'eHealth/resources', 'code' => 'patient']]]);
        }

        return new ServiceRequestDetails($resource);
    }

    /**
     * Validated list of the synthetic service requests.
     *
     * @param  list<array>  $resources
     * @return ServiceRequestGetMany
     */
    protected function serviceRequestList(array $resources): ServiceRequestGetMany
    {
        return new ServiceRequestGetMany(array_map(Arr::toSnakeCase(...), $resources));
    }

    /**
     * Validated result of checking one medical program.
     *
     * @param  ProgramQualificationStatus  $status
     * @param  string|null  $rejectionReason
     * @return ProgramQualificationGetMany
     */
    protected function qualifiedPrograms(
        ProgramQualificationStatus $status = ProgramQualificationStatus::VALID,
        ?string $rejectionReason = null,
    ): ProgramQualificationGetMany {
        return new ProgramQualificationGetMany([[
            'program_id' => (string) Str::uuid(),
            'program_name' => 'Synthetic program',
            'status' => $status->value,
            'rejection_reason' => $rejectionReason,
        ]]);
    }

    /**
     * Job eHealth processes the submitted request with.
     *
     * @param  string  $jobId
     * @return array{status: string, links: list<array{entity: string, href: string}>}
     */
    protected function submittedJob(string $jobId): array
    {
        return ['status' => 'pending', 'links' => [['entity' => 'job', 'href' => "/jobs/$jobId"]]];
    }

    /**
     * Response to a submitted request eHealth processes with the given job.
     *
     * @param  string  $jobId
     * @return EHealthResponse
     */
    protected function submittedJobResponse(string $jobId): EHealthResponse
    {
        return new EHealthResponse(
            new Response(202, [], json_encode(['data' => $this->submittedJob($jobId)], JSON_THROW_ON_ERROR)),
            static fn(EHealthResponse $response): array => $response->getData(),
        );
    }
}
