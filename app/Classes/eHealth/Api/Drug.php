<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Responses\Collections\DrugGetMany;
use App\Classes\eHealth\EHealthRequest as Request;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class Drug extends Request
{
    public const string URL = '/api/v3/drugs';

    /**
     * Receives a list of drugs.
     *
     * @param  array{
     *     innm_id?: string,
     *     innm_name?: string,
     *     innm_sctid?: string,
     *     innm_dosage_form?: string,
     *     innm_dosage_id?: string,
     *     innm_dosage_name?: string,
     *     medication_code_atc?: string,
     *     medical_program_id?: string,
     *     mr_blank_type?: string,
     *     dosage_form_is_dosed?: bool,
     *     medication_request_allowed?: bool,
     *     care_plan_activity_allowed?: bool,
     *     page?: int,
     *     page_size?: int
     * }  $filters
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://ehealthmisapi1.docs.apiary.io/#reference/public.-reimbursement/drugs/get-drugs-list-v3
     */
    public function getMany(array $filters = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));

        $mergedQuery = array_merge(
            [self::QUERY_PARAM_PAGE_SIZE => config('ehealth.api.page_size_max')],
            $filters
        );

        return $this->get(self::URL, $mergedQuery);
    }

    /**
     * Validate a list of medications.
     *
     * @param  EHealthResponse  $response
     * @return DrugGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): DrugGetMany
    {
        $validator = Validator::make(['drugs' => $response->getData()], [
            'drugs' => ['present', 'array', 'list'],
            ...collect($this->validationRules())->mapWithKeys(
                static fn(array $rules, string $field): array => ["drugs.*.$field" => $rules],
            )->all(),
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                class_basename($this) . ' validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return new DrugGetMany($validator->validate()['drugs']);
    }

    /**
     * List of validation rules for a medication, its ingredients and packages.
     *
     * @return array
     */
    protected function validationRules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'name' => ['required', 'string'],
            'form' => ['required', 'string'],
            'mr_blank_type' => ['nullable', 'string'],
            'dosage_form_is_dosed' => ['nullable', 'boolean'],
            'daily_dosage' => ['nullable', 'numeric'],
            'ingredients' => ['required', 'array', 'list'],
            'ingredients.*.id' => ['required', 'uuid'],
            'ingredients.*.name' => ['required', 'string'],
            'ingredients.*.is_primary' => ['nullable', 'boolean'],
            'ingredients.*.dosage' => ['required', 'array'],
            'ingredients.*.dosage.numerator_unit' => ['required', 'string'],
            'ingredients.*.dosage.numerator_value' => ['required', 'numeric'],
            'ingredients.*.dosage.denumerator_unit' => ['required', 'string'],
            'ingredients.*.dosage.denumerator_value' => ['required', 'numeric'],
            'program_medications' => ['nullable', 'array', 'list'],
            'program_medications.*.id' => ['required', 'uuid'],
            'program_medications.*.medication_request_allowed' => ['nullable', 'boolean'],
            'program_medications.*.max_daily_dosage' => ['nullable', 'numeric'],
            'program_medications.*.package_qty_divisible' => ['nullable', 'boolean'],
            'packages' => ['nullable', 'array', 'list'],
            'packages.*.package_qty' => ['nullable', 'numeric'],
            'packages.*.package_min_qty' => ['nullable', 'numeric'],
            'packages.*.max_request_dosage' => ['nullable', 'numeric'],
            'packages.*.container_dosage' => ['nullable', 'array'],
            'packages.*.container_dosage.numerator_unit' => ['nullable', 'string'],
            'packages.*.container_dosage.numerator_value' => ['nullable', 'numeric'],
        ];
    }
}
