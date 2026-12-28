<?php

declare(strict_types=1);

namespace App\Traits;

use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Employee\Employee;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Throwable;

trait SearchesElectronicReferrals
{
    #[Locked]
    public array $electronicReferralSearchResults = [];

    /**
     * Search electronic referrals in eHealth.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchElectronicReferrals(string $search): ?array
    {
        if (Auth::user()->cannot('search', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.search'));

            return [];
        }

        if ($this->personId === null || !isset($this->patientUuid) || $this->patientUuid === '') {
            return [];
        }

        try {
            $serviceRequests = $this->searchActiveByRequisition($this->patientUuid, $search);
        } catch (EHealthResponseException $exception) {
            if ($exception->response->status() === 403) {
                Session::flash('error', __('service-requests.not_found'));

                return [];
            }

            Session::flash('error', __('errors.ehealth.messages.electronic_referral_search_failed'));

            return [];
        } catch (Throwable) {
            Session::flash('error', __('errors.ehealth.messages.electronic_referral_search_failed'));

            return [];
        }

        $services = dictionary()->services()->flattened();
        $hasProcedureCategories = array_key_exists('eHealth/procedure_categories', $this->dictionaries);
        $hasDiagnosticReportCategories = array_key_exists('eHealth/diagnostic_report_categories', $this->dictionaries);
        $procedureCategories = array_keys($this->dictionaries['eHealth/procedure_categories'] ?? []);
        $diagnosticReportCategories = array_keys($this->dictionaries['eHealth/diagnostic_report_categories'] ?? []);
        $fallbackCategory = $hasProcedureCategories && !$hasDiagnosticReportCategories ? __('procedures.electronic_referral') : __('encounters.electronic_referral');

        $referrals = collect($serviceRequests)
            ->map(static function (ServiceRequestDetails $referral) use ($services, $hasProcedureCategories, $hasDiagnosticReportCategories, $procedureCategories, $diagnosticReportCategories, $fallbackCategory): array {
                $service = $services->firstWhere('id', data_get($referral, 'code.identifier.value'));
                $category = data_get($referral, 'category.coding.0.code');
                $remainingQuantity = data_get($referral, 'remaining_quantity.value');

                $result = [
                    'id' => $referral->get('id'),
                    'requisition' => $referral->get('requisition'),
                    'category' => $category ? __('care-plan.referral_category.'.$category) : $fallbackCategory,
                    'service' => $service,
                    'isExhausted' => $remainingQuantity !== null && (float) $remainingQuantity <= 0,
                ];

                if ($hasProcedureCategories) {
                    $result['isProcedureAllowed'] = $service !== null && in_array($service['category'] ?? null, $procedureCategories, true);
                }

                if ($hasDiagnosticReportCategories) {
                    $result['isDiagnosticReportAllowed'] = $service !== null && in_array($service['category'] ?? null, $diagnosticReportCategories, true);
                }

                return $result;
            })
            ->values()
            ->toArray();

        foreach ($referrals as $referral) {
            $this->electronicReferralSearchResults[$referral['id']] = $referral;
        }

        return $referrals;
    }

    /**
     * Get the service request found by the search from eHealth, null when it was not found or is already stored.
     *
     * @param  string  $uuid
     * @return ServiceRequestDetails|null
     * @throws EHealthConnectionException|EHealthResponseException|EHealthValidationException|ValidationException
     */
    protected function getSearchedElectronicReferral(string $uuid): ?ServiceRequestDetails
    {
        if (!isset($this->electronicReferralSearchResults[$uuid])) {
            return null;
        }

        $existing = MedicalEventsRepository::serviceRequest()->findByUuid($uuid);
        if ($existing !== null) {
            if ((int) $existing->personId !== $this->personId) {
                throw new InvalidArgumentException('A Service Request UUID already belongs to another patient.');
            }

            return null;
        }

        // Search results contain display labels, not the complete clinical resource.
        $referral = EHealth::serviceRequest()
            ->getById($this->patientUuid, $uuid)
            ->validate();
        Validator::make($referral->all(), [
            'id' => ['required', 'in:'.$uuid],
            'subject.identifier.value' => ['required', 'in:'.$this->patientUuid],
        ])->validate();

        return $referral;
    }

    /**
     * Search active Service Requests by requisition.
     *
     * @param  string  $patientId
     * @param  string  $search
     * @return list<ServiceRequestDetails>
     * @throws EHealthConnectionException|EHealthResponseException|EHealthValidationException|ValidationException
     */
    protected function searchActiveByRequisition(string $patientId, string $search): array
    {
        $search = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $search) ?? '');

        if ($search === '') {
            return [];
        }

        $serviceRequests = [];
        $page = 1;

        do {
            $response = EHealth::serviceRequest()->getBySearchParams($patientId, [
                'status' => 'active',
                'page' => $page,
            ]);

            $serviceRequests = [...$serviceRequests, ...$response->validate()];
            $page++;
        } while ($response->isNotLast());

        return collect($serviceRequests)
            ->filter(static function (ServiceRequestDetails $serviceRequest) use ($search): bool {
                $requisition = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $serviceRequest->get('requisition')) ?? '');

                return $requisition !== '' && str_contains($requisition, $search);
            })
            ->values()
            ->all();
    }

    protected function storeElectronicReferralIfMissing(string $uuid, Employee $employee): void
    {
        if ($this->personId === null) {
            return;
        }

        $referral = $this->getSearchedElectronicReferral($uuid);

        if ($referral === null) {
            return;
        }

        MedicalEventsRepository::serviceRequest()->storeExternalIfMissing($referral, $employee, $this->personId);
    }

    /**
     * Store the service requests found by the search unless they are already stored.
     *
     * @param  list<array{referral: ServiceRequestDetails, employee: Employee}>  $referrals
     * @return void
     */
    protected function storeElectronicReferralsIfMissing(array $referrals): void
    {
        if ($this->personId === null || $referrals === []) {
            return;
        }

        MedicalEventsRepository::serviceRequest()->storeExternalManyIfMissing($referrals, $this->personId);
    }
}
