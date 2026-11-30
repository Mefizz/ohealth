<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Forms;

use App\Core\Arr;
use App\Core\BaseForm;
use Carbon\CarbonImmutable;
use Closure;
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
     * Display values of the medical records which may be attached, keyed by "type:uuid".
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $medicalRecordLabels = [];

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
     * Validate the care plan before it is stored locally.
     * The selections are checked against the options of the current patient, encounter and facility,
     * and the fields resolved by the component (author, patient, facility, addresses) must be present.
     *
     * @param  list<string>  $coAuthorUuids  Employees who may be co-authors
     * @param  list<string>  $episodeUuids  Episodes which may be attached
     * @param  list<string>  $categoryCodes  Categories allowed for the diagnoses of the encounter
     * @return array
     * @throws ValidationException
     */
    public function validateForStorage(array $coAuthorUuids, array $episodeUuids, array $categoryCodes): array
    {
        return $this->validate(
            $this->storageRules($coAuthorUuids, $episodeUuids, $categoryCodes),
            $this->storageMessages()
        );
    }

    /**
     * Validate the care plan and the KEP fields before it is signed and sent to eHealth.
     *
     * @param  list<string>  $coAuthorUuids  Employees who may be co-authors
     * @param  list<string>  $episodeUuids  Episodes which may be attached
     * @param  list<string>  $categoryCodes  Categories allowed for the diagnoses of the encounter
     * @return array
     * @throws ValidationException
     */
    public function validateForSigning(array $coAuthorUuids, array $episodeUuids, array $categoryCodes): array
    {
        return $this->validate(
            [...$this->storageRules($coAuthorUuids, $episodeUuids, $categoryCodes), ...$this->signingRules()],
            $this->storageMessages()
        );
    }

    /**
     * Validation rules for signing.
     */
    public function rulesForSigning(): array
    {
        return array_merge($this->rules(), $this->signingRules());
    }

    /**
     * Rules of the care plan fields and of the selections allowed for the current patient, encounter and facility.
     *
     * @param  list<string>  $coAuthorUuids
     * @param  list<string>  $episodeUuids
     * @param  list<string>  $categoryCodes
     * @return array<string, mixed>
     */
    protected function storageRules(array $coAuthorUuids, array $episodeUuids, array $categoryCodes): array
    {
        return [
            ...$this->rules(),
            'category' => ['required', 'string', Rule::in($categoryCodes)],
            'context' => 'nullable|string|max:255',
            'title' => 'required|string|max:255',
            'periodStartTime' => 'nullable|date_format:H:i,H:i:s',
            'periodEnd' => [
                'nullable',
                'date_format:'.config('app.date_format'),
                // The end may be earlier than the start on the same day, which a date rule does not see
                fn (string $attribute, mixed $value, Closure $fail) => $this->periodEndsBeforeStart()
                    ? $fail(__('care-plan.period_end_before_start'))
                    : null,
            ],
            'periodEndTime' => 'nullable|date_format:H:i,H:i:s',
            'coAuthors' => 'array|list',
            'coAuthors.*' => ['nullable', 'uuid', Rule::in($coAuthorUuids)],
            'episodes' => 'array|list',
            'episodes.*' => 'array',
            'episodes.*.uuid' => ['required', 'uuid', 'distinct', Rule::in($episodeUuids)],
            'medicalRecords' => [
                'array',
                'list',
                fn (string $attribute, mixed $value, Closure $fail) => array_diff($this->medicalRecordKeys(), array_keys($this->medicalRecordLabels)) !== []
                    ? $fail(__('validation.exists', ['attribute' => __('care-plan.medical_record')]))
                    : null,
            ],
            'medicalRecords.*' => 'array',
            'authorUuid' => 'required|uuid',
            'patientUuid' => 'required|uuid',
            'legalEntityUuid' => 'required|uuid',
            'addresses' => 'required|array|min:1',
        ];
    }

    /**
     * Messages of the rules on the fields the component resolves, which the user cannot fix in the field itself.
     *
     * @return array<string, string>
     */
    protected function storageMessages(): array
    {
        return [
            'authorUuid.required' => __('care-plan.referral_api_no_active_employee'),
            'addresses.required' => __('care-plan.category_diagnosis_unavailable'),
            'addresses.min' => __('care-plan.category_diagnosis_unavailable'),
        ];
    }

    /**
     * Whether the end of the period is earlier than its start, comparing the dates together with the times.
     * A missing start time means the start of the day, a missing end time the end of the day.
     *
     * @return bool
     */
    protected function periodEndsBeforeStart(): bool
    {
        $moment = static fn (string $date, string $time): ?CarbonImmutable => rescue(
            static fn (): CarbonImmutable => CarbonImmutable::createFromFormat(
                '!'.config('app.date_format').' H:i:s',
                $date.' '.(strlen($time) === 5 ? $time.':00' : $time)
            ),
            null,
            false
        );
        $start = $moment($this->periodStart, $this->periodStartTime ?: '00:00:00');
        $end = $this->periodEnd === '' ? null : $moment($this->periodEnd, $this->periodEndTime ?: '23:59:59');

        return $start !== null && $end !== null && $end->lessThan($start);
    }

    /**
     * Attached medical records as "type:uuid" keys, the same keys their labels are stored under.
     *
     * @return list<string>
     */
    protected function medicalRecordKeys(): array
    {
        return collect($this->medicalRecords)->map(static function (array $record): string {
            $type = $record['type'] ?? data_get($record, 'identifier.type.coding.0.code', '');
            $uuid = $record['uuid'] ?? data_get($record, 'identifier.value', '');

            return is_string($type) && is_string($uuid) ? $type.':'.$uuid : '';
        })->unique()->values()->all();
    }

    public function periodStartIsoDate(): string
    {
        return CarbonImmutable::createFromFormat('!'.config('app.date_format'), $this->periodStart)->format('Y-m-d');
    }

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
     * Custom validation messages.
     */
    public function messages(): array
    {
        return [
            'periodEnd.after_or_equal' => __('care-plan.period_end_before_start'),
        ];
    }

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

    public static function buildCancelContent(array $snapshot, array $statusReason): array
    {
        Validator::make($snapshot, ['id' => ['required', 'uuid']])->validate();
        unset($snapshot['activities']);
        $snapshot['status_reason'] = $statusReason;

        return $snapshot;
    }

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
