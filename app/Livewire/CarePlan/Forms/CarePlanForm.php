<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Forms;

use App\Core\Arr;
use App\Core\BaseForm;
use App\Rules\AfterOrEqualDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CarePlanForm extends BaseForm
{
    public string $patient = '';
    public string $medical_number = '';
    public string $author = '';
    public array $coAuthors = [];
    public string $category = '';
    public string $context = '';
    public string $title = '';
    public string $intent = 'order';
    public string $periodStart = '';
    public string $periodStartTime = '';
    public string $periodEnd = '';
    public string $periodEndTime = '';
    public string $encounter = '';
    public string $description = '';
    public string $note = '';
    public string $informWith = '';
    public string $termsOfService = '';
    public array $episodes = [];
    public array $medicalRecords = [];
    public ?string $based_on = null;
    public ?string $part_of = null;

    /**
     * UUID of the care plan document, generated when the form is opened.
     *
     * @var string
     */
    #[Locked]
    public string $uuid = '';

    /**
     * eHealth UUID of the employee who authors the care plan, resolved by the component before mapping.
     *
     * @var string
     */
    #[Locked]
    public string $authorUuid = '';

    /**
     * eHealth UUID of the patient, resolved by the component before mapping.
     *
     * @var string
     */
    #[Locked]
    public string $patientUuid = '';

    /**
     * eHealth UUID of the current legal entity, resolved by the component before mapping.
     *
     * @var string
     */
    #[Locked]
    public string $legalEntityUuid = '';

    /**
     * Conditions of the selected encounter the care plan addresses, as codeable concepts.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $addresses = [];

    /**
     * Get the default validation rules.
     */
    public function rules(): array
    {
        return [
            'category' => 'required|string',
            'context' => 'nullable|string',
            'title' => 'required|string',
            'intent' => 'required|in:order',
            'periodStart' => 'required|date_format:'.config('app.date_format'),
            'periodEnd' => 'nullable|date_format:'.config('app.date_format').'|after_or_equal:periodStart',
            'encounter' => 'required|uuid',
            'description' => 'nullable|string',
            'note' => 'nullable|string',
            'informWith' => 'nullable|string',
            'termsOfService' => 'required|in:INPATIENT,OUTPATIENT',
            'episodes' => 'nullable|array',
            'medicalRecords' => 'nullable|array',
        ];
    }

    /**
     * Validate a new care plan before it is stored as a draft.
     *
     * @param  list<string>  $coAuthorUuids  Employees who may be co-authors
     * @param  list<string>  $episodeUuids  Episodes which may be attached
     * @return void
     * @throws ValidationException
     */
    public function doValidation(array $coAuthorUuids, array $episodeUuids): void
    {
        $this->validate($this->rulesForCreate($coAuthorUuids, $episodeUuids));
    }

    /**
     * Validate a new care plan together with the KEP fields before it is signed.
     *
     * @param  list<string>  $coAuthorUuids  Employees who may be co-authors
     * @param  list<string>  $episodeUuids  Episodes which may be attached
     * @return array<string, mixed>  The validated fields, the KEP ones among them
     * @throws ValidationException
     */
    public function doSigningValidation(array $coAuthorUuids, array $episodeUuids): array
    {
        return $this->validate([...$this->rulesForCreate($coAuthorUuids, $episodeUuids), ...$this->signingRules()]);
    }

    /**
     * Rules for a new care plan: its fields and the selections allowed for the patient, encounter and facility.
     * The fields the component fills (author, patient, facility, addresses) must be present as well.
     * The period must not end before it starts: the dates are compared by the base rules,
     * and the times as well when both of them are given.
     * Medical records cannot be attached yet, since the picker does not select a record of eHealth.
     *
     * @param  list<string>  $coAuthorUuids  Employees who may be co-authors
     * @param  list<string>  $episodeUuids  Episodes which may be attached
     * @return array<string, mixed>
     */
    protected function rulesForCreate(array $coAuthorUuids, array $episodeUuids): array
    {
        return [
            ...$this->rules(),
            'category' => ['required', 'string', Rule::in($this->categoryCodes())],
            'context' => 'nullable|string|max:255',
            'title' => 'required|string|max:255',
            'periodStartTime' => 'nullable|date_format:H:i',
            'periodEndTime' => [
                'nullable',
                'date_format:H:i',
                new AfterOrEqualDateTime($this->periodEnd, $this->periodStart, $this->periodStartTime, 'care_plan_period_start')
            ],
            'coAuthors' => 'array|list',
            'coAuthors.*' => ['nullable', 'uuid', Rule::in($coAuthorUuids)],
            'episodes' => 'array|list',
            'episodes.*' => 'array',
            'episodes.*.uuid' => ['required', 'uuid', 'distinct', Rule::in($episodeUuids)],
            'medicalRecords' => 'prohibited',
            'authorUuid' => 'required|uuid',
            'patientUuid' => 'required|uuid',
            'legalEntityUuid' => 'required|uuid',
            'addresses' => 'required|array|min:1',
        ];
    }

    /**
     * Validation rules for signing.
     *
     * @deprecated Used only by the legacy CarePlanCreate and CarePlanUpdate; the new components validate with
     *  doValidation() and doSigningValidation().
     *  TODO: remove together with the legacy care plan components.
     */
    public function rulesForSigning(): array
    {
        return array_merge($this->rules(), $this->signingRules());
    }

    /**
     * Categories the care plan may have for the conditions it addresses, by the official allowlists
     * of the care plan configuration: https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/19626885125
     *
     * @return list<string>
     */
    public function categoryCodes(): array
    {
        $allowlists = json_decode(file_get_contents(resource_path('care-plan-category-conditions.json')), true, 512, JSON_THROW_ON_ERROR);

        return collect($this->addresses)
            ->flatMap(static fn (array $address): array => $address['coding'] ?? [])
            ->flatMap(static fn (array $coding): array => array_keys(array_filter(
                $allowlists[$coding['system'] ?? ''] ?? [],
                static fn (array $codes): bool => in_array($coding['code'] ?? null, $codes, true)
            )))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Model DTO maps the period of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public function periodStartIsoDate(): string
    {
        return CarbonImmutable::createFromFormat('!'.config('app.date_format'), $this->periodStart)->format('Y-m-d');
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Model DTO maps the period of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public function periodEndIsoDate(): ?string
    {
        return $this->periodEnd !== ''
            ? CarbonImmutable::createFromFormat('!'.config('app.date_format'), $this->periodEnd)->format('Y-m-d')
            : null;
    }

    /**
     * Localized attribute names for validation errors.
     */
    public function validationAttributes(): array
    {
        return [
            'category' => __('care-plan.category'),
            'context' => __('care-plan.context'),
            'title' => __('care-plan.name_care_plan'),
            'intent' => __('care-plan.intention'),
            'periodStart' => __('care-plan.date_and_time_start'),
            'periodEnd' => __('care-plan.date_and_time_end'),
            'encounter' => __('care-plan.encounter'),
            'periodStartTime' => __('care-plan.date_and_time_start'),
            'periodEndTime' => __('care-plan.date_and_time_end'),
            'coAuthors.*' => __('care-plan.co-author'),
            'episodes.*' => __('care-plan.episode'),
            'medicalRecords.*' => __('care-plan.medical_record'),
            'description' => __('care-plan.extended_description'),
            'note' => __('care-plan.notes'),
            'informWith' => __('care-plan.inform_with'),
            'termsOfService' => __('forms.providing_condition'),
            'knedp' => __('forms.knedp') ?? 'КНЕДП',
            'keyContainer' => __('forms.key_container') ?? 'Ключ-контейнер',
            'password' => __('forms.password'),
        ];
    }

    /**
     * Custom validation messages. The fields the component fills cannot be fixed by the user,
     * so their messages tell what is missing for the care plan.
     */
    public function messages(): array
    {
        return [
            'periodEnd.after_or_equal' => __('care-plan.period_end_before_start'),
            'authorUuid.required' => __('care-plan.referral_api_no_active_employee'),
            'addresses.required' => __('care-plan.category_diagnosis_unavailable'),
            'addresses.min' => __('care-plan.category_diagnosis_unavailable'),
            'medicalRecords.prohibited' => __('care-plan.medical_records_unavailable'),
        ];
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Ehealth DTO maps the payload of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public static function buildCreateContent(array $resource): array
    {
        Validator::make($resource, [
            'id' => ['required', 'uuid'], 'title' => ['required', 'string'],
            'category.coding' => ['required', 'array', 'min:1'],
            'period.start' => ['required', 'date'],
            'encounter.identifier.value' => ['required', 'uuid'],
            'author.identifier.value' => ['required', 'uuid'],
            'addresses' => ['required', 'array', 'min:1'],
            'termsOfService.coding' => ['required', 'array', 'min:1'],
        ])->validate();
        $content = array_intersect_key($resource, array_flip(['id', 'category', 'title', 'description', 'period', 'supportingInfo', 'note', 'encounter', 'addresses', 'author', 'contributor', 'termsOfService', 'informWith']));
        $content['intent'] = 'order';
        $content['status'] = 'new';

        return self::resourcePayload($content);
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Ehealth DTO maps the payload of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public static function buildCancelContent(array $snapshot, array $statusReason): array
    {
        Validator::make($snapshot, ['id' => ['required', 'uuid']])->validate();
        unset($snapshot['activities']);
        $snapshot['status_reason'] = $statusReason;

        return $snapshot;
    }

    /**
     * @deprecated Used only by the legacy care plan components; the Ehealth DTO maps the payload of a new care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    private static function resourcePayload(array $data): array
    {
        $result = [];
        foreach (Arr::toSnakeCase($data) as $key => $value) {
            if (is_array($value)) {
                $value = self::resourcePayload($value);
            }
            if ($value !== null && $value !== '' && $value !== []) {
                $result[$key] = $value;
            }
        }

        return array_is_list($data) ? array_values($result) : $result;
    }
}
