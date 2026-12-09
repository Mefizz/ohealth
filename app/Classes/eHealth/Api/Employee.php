<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetails;
use App\Classes\eHealth\EHealthRequest;
use App\Classes\eHealth\EHealthResponse;
use App\Core\Arr;
use GuzzleHttp\Promise\PromiseInterface;
use App\Exceptions\EHealth\EHealthConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class Employee extends EHealthRequest
{
    public const string URL = '/api/employees';

    public const string STATS_URL = '/api/stats/employees';

    /**
     * If true, groups the response by entities associated with the employee, e.g., employee itself, party, educations, specialities, etc.
     */
    public bool $groupByEntities = false;

    /**
     * Gets a single page of employees from E-Health.
     * It now attaches a validator to process the response.
     *
     * @param  array  $filters  An associative array of query parameters to filter the results.
     * @param  int  $page  The page number to fetch.
     * @param  bool  $withIdentity  Retain division and tax identity for request matching and for linking synced positions to divisions.
     * @return PromiseInterface|EHealthResponse The EHealthResponse object containing the validated and transformed data.
     * @throws EHealthConnectionException
     */
    public function getMany(array $filters, int $page = 1, bool $withIdentity = false): PromiseInterface|EHealthResponse
    {
        $this->setValidator(fn (EHealthResponse $response): array => $this->validateMany($response, $withIdentity));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $filters,
            ['page' => $page]
        );

        return $this->get(self::URL, $mergedQuery);
    }

    /**
     * @throws EHealthConnectionException
     */
    public function getDetails(string $uuid, $query = null, bool $groupByEntities = false): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDetails(...));
        $this->groupByEntities = $groupByEntities;

        return $this->get(self::URL . '/' . $uuid, $query);
    }

    /**
     * Get Employee short details: position and party name of the employee.
     *
     * Documented in the preprod General MIS API 9.15.9 and absent from the prod 9.15.3 specification. Scope employee:read.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/GET/api/employees/{employee_id}/short
     *
     * @param  string  $uuid  Employee id in eHealth.
     * @return PromiseInterface|EHealthResponse Response with the validateShortDetails() validator attached.
     * @throws EHealthConnectionException
     */
    public function getShortDetails(string $uuid): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateShortDetails(...));

        return $this->get(self::URL . '/' . $uuid . '/short');
    }

    /**
     * Search Employees: public search of employees with their division and legal entity.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-portal-and-reports/GET/api/stats/employees
     *
     * @param  array  $filters  Query parameters documented for the operation, e.g. division_id, full_name, speciality.
     * @param  int  $page  The page number to fetch.
     * @return PromiseInterface|EHealthResponse Response with the validateSearch() validator attached.
     * @throws EHealthConnectionException
     */
    public function search(array $filters, int $page = 1): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSearch(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $filters,
            ['page' => $page]
        );

        return $this->get(self::STATS_URL, $mergedQuery);
    }

    /**
     * Search Employee Details: public details of an employee with party, division and legal entity.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-portal-and-reports/GET/api/stats/employees/{id}
     *
     * @param  string  $uuid  Employee id in eHealth.
     * @return PromiseInterface|EHealthResponse Response with the validateSearchDetails() validator attached.
     * @throws EHealthConnectionException
     */
    public function searchDetails(string $uuid): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSearchDetails(...));

        return $this->get(self::STATS_URL . '/' . $uuid);
    }

    /**
     * Deactivate an employee with 'DISMISSED' status.
     *
     * @param  string  $id  The UUID of the employee.
     * @param  string  $endDate  The end date in 'Y-m-d' format.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthResponseException
     */
    public function deactivate(string $id, ?string $endDate = null, string $status = 'STOPPED'): PromiseInterface|EHealthResponse
    {
        $payload = [
            'status' => $status,
        ];

        // ENTERED_IN_ERROR must not include end_date (п.4.1.2).
        if ($status === 'STOPPED' && $endDate !== null && $endDate !== '') {
            $payload['end_date'] = $endDate;
        }

        return $this->patch(self::URL . '/' . $id . '/actions/deactivate', $payload);
    }

    /**
     * Validates the response for a list of employees.
     *
     * Get Employees list: start_date and end_date are UTC timestamps, is_active is absent.
     * employee_type is required for local storage. Dates are returned as Y-m-d.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @param  bool  $withIdentity  Keep division, division_id and party.tax_id.
     * @return array The validated and transformed data.
     */
    protected function validateMany(EHealthResponse $response, bool $withIdentity = false): array
    {
        $transformedData = [];
        foreach ($response->getData() as $item) {
            $transformedData[] = self::replaceEHealthPropNames($item);
        }

        $rules = [
            '*' => 'required|array',
            '*.uuid' => 'required|uuid',
            '*.status' => 'required|string',
            '*.position' => 'required|string',
            '*.employee_type' => 'required|string',
            '*.start_date' => 'required|date',
            '*.end_date' => 'nullable|date',
            '*.is_active' => 'sometimes|boolean',
            '*.party' => 'required|array',
            '*.party.uuid' => 'required|uuid',
            '*.party.no_tax_id' => 'sometimes|boolean',
            '*.party.first_name' => 'required|string',
            '*.party.last_name' => 'required|string',
            '*.party.second_name' => 'nullable|string',
            '*.doctor' => 'sometimes|array',
            '*.doctor.specialities' => 'required_with:*.doctor|array',
            '*.doctor.specialities.*.speciality' => 'required_with:*.doctor|string',
            '*.doctor.specialities.*.speciality_officio' => 'required_with:*.doctor|boolean',
            '*.doctor.specialities.*.attestation_date' => 'required_with:*.doctor|date_format:Y-m-d',
            '*.doctor.specialities.*.attestation_name' => 'required_with:*.doctor|string',
            '*.doctor.specialities.*.certificate_number' => 'required_with:*.doctor|string',
            '*.doctor.specialities.*.level' => 'string',
        ];

        if ($withIdentity) {
            $rules += [
                '*.division' => 'nullable|array',
                '*.division.uuid' => 'sometimes|uuid',
                '*.division_id' => 'nullable|uuid',
                '*.party.tax_id' => 'nullable|string',
            ];
        }

        $validator = Validator::make($transformedData, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth Employee validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return array_map(static function (array $employee): array {
            $employee['start_date'] = Carbon::parse($employee['start_date'])->toDateString();
            if (isset($employee['end_date'])) {
                $employee['end_date'] = Carbon::parse($employee['end_date'])->toDateString();
            }

            return $employee;
        }, $validator->validated());
    }

    /**
     * Validates the response for a single employee.
     *
     * start_date and end_date are returned as Y-m-d.
     * Grouped result: a section absent in the response is null, an explicit null or empty list is [].
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated and transformed data.
     */
    protected function validateDetails(EHealthResponse $response): array
    {
        $transformedData = self::replaceEHealthPropNames($response->getData());

        $employeeTypeKey = strtolower($transformedData['employee_type'] ?? '');
        $medTypes = implode(',', config('ehealth.medical_employees', []));

        $rules = [
            'uuid' => 'required|uuid',
            'status' => 'required|string',
            'position' => 'required|string',
            'employee_type' => 'required|string',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date',
            'is_active' => 'required|boolean',

            'division' => 'nullable|array',

            'party' => 'required|array',
            'party.uuid' => 'required|uuid',
            'party.no_tax_id' => 'sometimes|boolean',
            'party.tax_id' => 'required|string',
            'party.first_name' => 'required|string',
            'party.last_name' => 'required|string',
            'party.second_name' => 'nullable|string',
            'party.about_myself' => 'nullable|string',
            'party.working_experience' => 'nullable|integer',
            'party.gender' => 'nullable|string',
            'party.birth_date' => 'required|date',
            'party.verification_status' => 'required|string|in:VERIFIED,VERIFICATION_NEEDED,NOT_VERIFIED',
            'party.declaration_count' => 'nullable|integer',
            'party.declaration_limit' => 'nullable|integer',

            'party.phones' => 'nullable|array',
            'party.phones.*.type' => 'required|string',
            'party.phones.*.number' => 'required|string',

            'party.documents' => 'nullable|array',
            'party.documents.*.type' => 'required|string',
            'party.documents.*.number' => 'required|string',
            'party.documents.*.issued_by' => 'nullable|string',
            'party.documents.*.issued_at' => 'nullable|date_format:Y-m-d',
            'party.documents.*.expiration_date' => 'nullable|date_format:Y-m-d',
        ];

        if (!empty($employeeTypeKey)) {
            $rules[$employeeTypeKey] = 'required_if:employee_type,' . $medTypes . '|array';

            $rules["{$employeeTypeKey}.specialities"] = "nullable|array"; // TODO temporary fix for data inconsistency with eHealth
            $rules["{$employeeTypeKey}.specialities.*.speciality"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.speciality_officio"] = "required|boolean";
            $rules["{$employeeTypeKey}.specialities.*.attestation_date"] = "required|date_format:Y-m-d";
            $rules["{$employeeTypeKey}.specialities.*.attestation_name"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.certificate_number"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.level"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.qualification_type"] = "required|string";
            $rules["{$employeeTypeKey}.specialities.*.valid_to_date"] = 'nullable|date_format:Y-m-d';

            $rules["{$employeeTypeKey}.educations"] = "required_with:{$employeeTypeKey}|array|min:1";
            $rules["{$employeeTypeKey}.educations.*.city"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.country"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.degree"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.diploma_number"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.institution_name"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.speciality"] = "required|string";
            $rules["{$employeeTypeKey}.educations.*.issued_date"] = "nullable|date_format:Y-m-d";

            $rules["{$employeeTypeKey}.science_degree"] = 'nullable|array';
            $rules["{$employeeTypeKey}.science_degree.country"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.city"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.degree"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.institution_name"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.diploma_number"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.speciality"] = "required_with:{$employeeTypeKey}.science_degree|string";
            $rules["{$employeeTypeKey}.science_degree.issued_date"] = 'nullable|date_format:Y-m-d';

            $rules["{$employeeTypeKey}.qualifications"] = 'sometimes|array';
            $rules["{$employeeTypeKey}.qualifications.*.type"] = "required_with:{$employeeTypeKey}.qualifications|string";
            $rules["{$employeeTypeKey}.qualifications.*.institution_name"] = "required_with:{$employeeTypeKey}.qualifications|string";
            $rules["{$employeeTypeKey}.qualifications.*.speciality"] = "required_with:{$employeeTypeKey}.qualifications|string";
            $rules["{$employeeTypeKey}.qualifications.*.issued_date"] = "nullable|date_format:Y-m-d"; // optional because of the sync with test eHealth instance
            $rules["{$employeeTypeKey}.qualifications.*.certificate_number"] = "nullable|string"; // optional because of the sync with test instance
            //            $rules["{$employeeTypeKey}.qualifications.*.valid_to"] = "nullable|date_format:Y-m-d|after_or_equal:{$employeeTypeKey}.qualifications.*.issued_date";
            $rules["{$employeeTypeKey}.qualifications.*.valid_to"] = "nullable|date_format:Y-m-d";
            $rules["{$employeeTypeKey}.qualifications.*.additional_info"] = 'nullable|string';
        }

        $validator = Validator::make($transformedData, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth Employee validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        $validated = $validator->validated();

        $validated['start_date'] = Carbon::parse($validated['start_date'])->toDateString();
        if (isset($validated['end_date'])) {
            $validated['end_date'] = Carbon::parse($validated['end_date'])->toDateString();
        }

        if (!$this->groupByEntities) {
            return $validated;
        }

        $party = Arr::pull($validated, 'party', []);
        $doctorData = Arr::pull($validated, $employeeTypeKey, []);
        $receivedParty = $transformedData['party'] ?? [];
        $receivedDoctorData = $transformedData[$employeeTypeKey] ?? [];

        $section = static fn (?array $source, ?array $received, string $key): ?array => is_array($received) && array_key_exists($key, $received)
            ? (($source ?? [])[$key] ?? [])
            : null;

        return [
            'employee' => new EmployeeDetails($validated),
            'party' => Arr::except($party, ['documents', 'phones']),
            'documents' => $section($party, $receivedParty, 'documents'),
            'phones' => $section($party, $receivedParty, 'phones'),
            'educations' => $section($doctorData, $receivedDoctorData, 'educations'),
            'specialities' => $section($doctorData, $receivedDoctorData, 'specialities'),
            'qualifications' => $section($doctorData, $receivedDoctorData, 'qualifications'),
            'scienceDegree' => $section($doctorData, $receivedDoctorData, 'science_degree'),
            'division' => $validated['division'] ?? null,
        ];
    }

    /**
     * Validates the Get Employee short details response.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated data with id renamed to uuid.
     * @throws ValidationException
     */
    protected function validateShortDetails(EHealthResponse $response): array
    {
        return $this->validateWithRules(self::replaceEHealthPropNames($response->getData()), [
            'uuid' => 'required|uuid',
            'position' => 'required|string',
            'party' => 'required|array',
            'party.uuid' => 'required|uuid',
            'party.first_name' => 'required|string',
            'party.last_name' => 'required|string',
            'party.second_name' => 'nullable|string',
        ], 'short details');
    }

    /**
     * Validates the Search Employees response items.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated items with id renamed to uuid.
     * @throws ValidationException
     */
    protected function validateSearch(EHealthResponse $response): array
    {
        $items = array_map(
            static fn (mixed $item): mixed => is_array($item) ? self::replaceEHealthPropNames($item) : $item,
            $response->getData()
        );

        return $this->validateWithRules($items, [
            '*' => 'required|array',
            '*.uuid' => 'required|uuid',
            '*.party' => 'sometimes|array',
            '*.party.uuid' => 'required_with:*.party|uuid',
            '*.party.first_name' => 'required_with:*.party|string',
            '*.party.last_name' => 'required_with:*.party|string',
            '*.party.second_name' => 'nullable|string',
            '*.party.is_available' => 'required_with:*.party|boolean',
            '*.party.specialities' => 'present_with:*.party|array',
            ...$this->specialityRules('*.party.specialities.*'),
            '*.division' => 'required|array',
            '*.division.uuid' => 'required|uuid',
            '*.division.name' => 'required|string',
            '*.division.addresses' => 'nullable|array',
            '*.legal_entity' => 'required|array',
            '*.legal_entity.uuid' => 'required|uuid',
            '*.legal_entity.name' => 'required|string',
            '*.legal_entity.status' => 'required|string|in:ACTIVE,SUSPENDED,CLOSED',
        ], 'search');
    }

    /**
     * Validates the Search Employee Details response.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated data with id renamed to uuid.
     * @throws ValidationException
     */
    protected function validateSearchDetails(EHealthResponse $response): array
    {
        return $this->validateWithRules(self::replaceEHealthPropNames($response->getData()), [
            'uuid' => 'required|uuid',
            'position' => 'required|string',
            'employee_type' => 'required|string',
            'party' => 'sometimes|array',
            'party.uuid' => 'required_with:party|uuid',
            'party.first_name' => 'required_with:party|string',
            'party.last_name' => 'required_with:party|string',
            'party.second_name' => 'nullable|string',
            'party.is_available' => 'required_with:party|boolean',
            'party.minfin_validation_status' => 'required_with:party|string',
            'party.verification_status' => 'nullable|string',
            'party.working_experience' => 'nullable|numeric',
            'party.about_myself' => 'nullable|string',
            'party.educations' => 'present_with:party|array',
            'party.educations.*.country' => 'required|string',
            'party.educations.*.city' => 'required|string',
            'party.educations.*.institution_name' => 'required|string',
            'party.educations.*.issued_date' => 'nullable|date',
            'party.educations.*.diploma_number' => 'required|string',
            'party.educations.*.degree' => 'required|string',
            'party.educations.*.speciality' => 'required|string',
            'party.qualifications' => 'nullable|array',
            'party.qualifications.*.type' => 'required|string',
            'party.qualifications.*.institution_name' => 'required|string',
            'party.qualifications.*.speciality' => 'required|string',
            'party.qualifications.*.issued_date' => 'required|date',
            'party.qualifications.*.certificate_number' => 'required|string',
            'party.qualifications.*.valid_to' => 'nullable|date',
            'party.qualifications.*.additional_info' => 'nullable|string',
            'party.specialities' => 'present_with:party|array',
            ...$this->specialityRules('party.specialities.*'),
            'party.science_degree' => 'nullable|array',
            'party.science_degree.country' => 'required_with:party.science_degree|string',
            'party.science_degree.city' => 'required_with:party.science_degree|string',
            'party.science_degree.degree' => 'required_with:party.science_degree|string',
            'party.science_degree.institution_name' => 'required_with:party.science_degree|string',
            'party.science_degree.diploma_number' => 'required_with:party.science_degree|string',
            'party.science_degree.speciality' => 'required_with:party.science_degree|string',
            'party.science_degree.issued_date' => 'nullable|date',
            'division' => 'required|array',
            'division.uuid' => 'required|uuid',
            'division.name' => 'required|string',
            'division.type' => 'required|string|in:CLINIC,AMBULANT_CLINIC,FAP',
            'division.addresses' => 'required|array',
            'division.addresses.country' => 'required|string|in:UA',
            'legal_entity' => 'required|array',
            'legal_entity.uuid' => 'required|uuid',
            'legal_entity.name' => 'required|string',
            'legal_entity.status' => 'required|string|in:ACTIVE,SUSPENDED,CLOSED',
        ], 'search details');
    }

    /**
     * Rules of a speciality item returned by the public search operations.
     *
     * @param  string  $prefix  Validation key of the speciality item, e.g. party.specialities.*.
     * @return array<string, string>
     */
    protected function specialityRules(string $prefix): array
    {
        return [
            $prefix . '.speciality' => 'required|string',
            $prefix . '.speciality_officio' => 'required|boolean',
            $prefix . '.level' => 'required|string',
            $prefix . '.qualification_type' => 'required|string',
            $prefix . '.attestation_name' => 'required|string',
            $prefix . '.attestation_date' => 'required|date',
            $prefix . '.valid_to_date' => 'nullable|date',
            $prefix . '.certificate_number' => 'required|string',
        ];
    }

    /**
     * Validates response data with the given rules and logs the failure to the eHealth error channel.
     *
     * @param  array  $data  Response data to validate.
     * @param  array  $rules  Laravel validation rules.
     * @param  string  $operation  Operation name used in the log message.
     * @return array The validated data.
     * @throws ValidationException
     */
    protected function validateWithRules(array $data, array $rules, string $operation): array
    {
        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                "EHealth Employee {$operation} validation failed: " . implode(', ', $validator->errors()->all())
            );
        }

        return $validator->validate();
    }

    /**
     * Replaces eHealth property names with the ones used in the application (e.g., id -> uuid).
     *
     * @param  array  $properties  Raw properties from a single API item.
     * @return array Properties with application-friendly names.
     */
    protected static function replaceEHealthPropNames(array $properties): array
    {
        $replaced = [];
        foreach ($properties as $name => $value) {
            switch ($name) {
                case 'id':
                    $replaced['uuid'] = $value;
                    break;
                case 'party':
                    $value['uuid'] = $value['id'];
                    unset($value['id']);
                    $replaced['party'] = $value;
                    break;
                case 'division':
                    if (is_array($value)) {
                        $value['uuid'] = $value['id'];
                        unset($value['id']);
                    }
                    $replaced['division'] = $value;
                    break;
                case 'legal_entity':
                    if (is_array($value)) {
                        $value['uuid'] = $value['id'];
                        unset($value['id']);
                    }
                    $replaced['legal_entity'] = $value;
                    break;
                default:
                    $replaced[$name] = $value;
                    break;
            }
        }

        return $replaced;
    }
}
