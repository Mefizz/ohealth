<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest;

use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Throwable;

class ServiceRequestIndex extends ServiceRequestComponent
{
    /**
     * Statuses the search is repeated for, since eHealth returns only active service requests when none is given.
     *
     * @var list<string>
     */
    protected const array SEARCH_STATUSES = ['active', 'completed', 'entered_in_error', 'recalled'];

    public string $requisition = '';

    /**
     * Service requests found in eHealth.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $searchResults = [];

    public bool $hasSearched = false;

    public ?string $errorMessage = null;

    /**
     * Find the service requests with the entered number in eHealth.
     *
     * @return void
     */
    public function search(): void
    {
        if (Auth::user()->cannot('search', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.search'));

            return;
        }

        $this->reset('searchResults', 'pendingCompletions', 'errorMessage', 'hasSearched');

        $this->requisition = $this->formatRequisition($this->requisition);

        $this->validate(
            ['requisition' => ['required', 'string', 'max:19']],
            attributes: ['requisition' => __('referrals.requisition')],
        );

        try {
            $this->searchResults = $this->searchInEHealth();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $this->errorMessage = __('referrals.messages.search_failed');
            $exception->handle('Error while searching for service requests');

            return;
        } catch (Throwable $exception) {
            $this->errorMessage = __('referrals.messages.search_failed');
            $this->handleOperationErrors($exception, 'Service requests are not found', $this->errorMessage);

            return;
        }

        $this->hasSearched = true;
        $this->restoreCompletionTracking();
    }

    /**
     * Render the search page of service requests.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.service-request.service-request-index');
    }

    /**
     * {@inheritDoc}
     */
    protected function findServiceRequest(string $uuid): ?array
    {
        return array_find(
            $this->searchResults,
            static fn (array $serviceRequest): bool => $serviceRequest['id'] === $uuid,
        );
    }

    /**
     * {@inheritDoc}
     */
    protected function updateServiceRequest(string $uuid, array $changes): void
    {
        $this->searchResults = array_map(
            static fn (array $serviceRequest): array => $serviceRequest['id'] === $uuid
                ? [...$serviceRequest, ...$changes]
                : $serviceRequest,
            $this->searchResults,
        );
    }

    /**
     * Get the service requests with the entered number in every status, each of them once.
     *
     * @return list<array<string, mixed>>
     */
    protected function searchInEHealth(): array
    {
        $serviceRequests = [];

        foreach (self::SEARCH_STATUSES as $status) {
            $page = 1;

            do {
                $response = EHealth::serviceRequest()->searchForServiceRequestsByParams([
                    'requisition' => $this->requisition,
                    'status' => $status,
                    'page' => $page,
                    'page_size' => 100,
                ]);
                $serviceRequests = [...$serviceRequests, ...$response->validate()];
                $totalPages = (int) ($response->getPaging()['total_pages'] ?? 1);
                $page++;
            } while ($page <= $totalPages);
        }

        return collect($serviceRequests)
            ->unique('id')
            ->map(static fn (ServiceRequestDetails $serviceRequest): array => $serviceRequest->all())
            ->values()
            ->all();
    }

    /**
     * Mark the found service requests completed by the legal entity and follow the completions eHealth has not processed.
     *
     * @return void
     */
    protected function restoreCompletionTracking(): void
    {
        $serviceRequests = ServiceRequestRequest::whereIn('uuid', array_column($this->searchResults, 'id'))
            ->withSubmissionsBy(legalEntity(), self::COMPLETE_SCOPE)
            ->get();

        foreach ($serviceRequests as $serviceRequest) {
            $completion = $serviceRequest->ehealthLinks->first();

            if ($completion === null) {
                continue;
            }

            $this->updateServiceRequest($serviceRequest->uuid, ['hasCompletion' => true]);

            if ($completion->status === JobStatus::PENDING->value) {
                $this->pendingCompletions[$serviceRequest->uuid] = true;
            }
        }
    }
}
