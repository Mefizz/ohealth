<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequestRequest\Forms;

use App\Dto\DosageInstruction\Ehealth as DosageInstructionEhealth;
use App\Enums\CarePlanActivityKind;
use App\Enums\ResourceType;
use App\Livewire\ClinicalRequest\Forms\ClinicalRequestDraftForm;
use App\Models\CarePlanActivity;
use App\Services\Dictionary\MedicationProgramPicker;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Livewire\Attributes\Locked;

/**
 * Draft of a request to issue a prescription, which is stored, checked with the medical program and signed.
 */
class MedicationRequestDraftForm extends ClinicalRequestDraftForm
{
    /**
     * Mark the signature starts with once the doctor has confirmed an exceeded daily dose.
     */
    public const string DOSE_EXCESS_MARK = '(!)';

    /**
     * Longest course in days when the medical program sets no limit.
     */
    protected const int DEFAULT_MAX_DURATION = 90;

    /**
     * Number of quantities offered for a package when eHealth does not limit the quantity.
     */
    protected const int QUANTITY_OPTIONS_LIMIT = 100;

    /**
     * Prescriptions are redeemed in a pharmacy.
     *
     * @var string
     */
    #[Locked]
    public string $intent = 'order';

    #[Locked]
    public string $category = 'community';

    /**
     * UUID of the division the prescription is issued in.
     *
     * @var string
     */
    #[Locked]
    public string $divisionUuid = '';

    /**
     * UUID of the medication as the dosage of its international nonproprietary name.
     *
     * @var string
     */
    #[Locked]
    public string $medicationId = '';

    #[Locked]
    public string $medicationName = '';

    #[Locked]
    public string $quantitySystem = DosageInstructionEhealth::UNIT_SYSTEM;

    /**
     * Unit of the medication the quantity and the doses are counted in.
     *
     * @var string
     */
    #[Locked]
    public string $quantityCode = '';

    public int|float|string|null $quantity = null;

    /**
     * Volume of the primary package, empty when it does not matter.
     *
     * @var string
     */
    public string $containerVolume = '';

    #[Locked]
    public string $containerUnit = '';

    /**
     * Length of the course in days, both the first and the last days included.
     *
     * @var int|string|null
     */
    public int|string|null $durationDays = 30;

    /**
     * How the patient takes the medication.
     *
     * @var string
     */
    public string $signature = '';

    public string $patientInstruction = '';

    public int|float|string|null $maxDosePerAdministration = null;

    /**
     * The highest dose a day.
     *
     * @var int|float|string|null
     */
    public int|float|string|null $maxDosePerPeriod = null;

    /**
     * Whether the doctor has confirmed a daily dose above the recommended one.
     *
     * @var bool
     */
    public bool $isDoseExcessConfirmed = false;

    public string $note = '';

    /**
     * Prescriptions are based on the activities that request medications.
     *
     * @return CarePlanActivityKind
     */
    public function activityKind(): CarePlanActivityKind
    {
        return CarePlanActivityKind::MEDICATION_REQUEST;
    }

    /**
     * Prescribed medication.
     *
     * @return array{uuid: string, type: string}
     */
    public function requestedProduct(): array
    {
        return ['uuid' => $this->medicationId, 'type' => ResourceType::MEDICATION->value];
    }

    /**
     * UUID of the medical program sent to eHealth: a prescription without a chosen program is issued under the default one.
     *
     * @return string
     */
    public function effectiveProgramId(): string
    {
        return MedicationProgramPicker::resolve($this->programId);
    }

    /**
     * Name of the medical program, an empty string when it is not in the dictionary.
     *
     * @return string
     */
    public function programName(): string
    {
        return (string) data_get($this->program(), 'name');
    }

    /**
     * Whether eHealth does not inform patients about prescriptions of the medical program.
     *
     * @return bool
     */
    public function isNotificationDisabled(): bool
    {
        return (bool) data_get($this->program(), 'medical_program_settings.request_notification_disabled', false);
    }

    /**
     * Longest course in days the medical program allows.
     *
     * @return int
     */
    public function maxDurationDays(): int
    {
        return (int) (data_get($this->program(), 'medical_program_settings.request_max_period_day') ?: self::DEFAULT_MAX_DURATION);
    }

    /**
     * Medical program the prescription is issued under, null when it is not in the dictionary.
     *
     * @return array|null
     */
    protected function program(): ?array
    {
        return dictionary()->medicalPrograms()->firstWhere('id', $this->effectiveProgramId());
    }

    /**
     * Signature sent to eHealth, marked when the doctor has confirmed an exceeded daily dose.
     *
     * @return string
     */
    public function signatureText(): string
    {
        return $this->isDoseExcessConfirmed ? self::DOSE_EXCESS_MARK . ' ' . $this->signature : $this->signature;
    }

    /**
     * Last day of the course, null until its first day and length are filled in.
     *
     * @return CarbonImmutable|null
     */
    public function courseEnd(): ?CarbonImmutable
    {
        if (!is_numeric($this->durationDays) || (int) $this->durationDays < 1
            || !CarbonImmutable::hasFormat($this->startedAt, config('app.date_format'))) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!' . config('app.date_format'), $this->startedAt)
            ->addDays((int) $this->durationDays - 1);
    }

    /**
     * Calculate the end of the course from its first day and length.
     *
     * @return void
     */
    public function fillCourseEnd(): void
    {
        $this->endedAt = (string) $this->courseEnd()?->format(config('app.date_format'));
    }

    /**
     * Prescribe the medication, forgetting what was filled in for the previous one.
     *
     * @param  array{uuid: string, name: string, unit: string, containerUnit: string}  $medication
     * @return void
     */
    public function fillMedication(array $medication): void
    {
        $this->reset('quantity', 'containerVolume', 'maxDosePerAdministration', 'maxDosePerPeriod', 'isDoseExcessConfirmed');

        $this->medicationId = $medication['uuid'];
        $this->medicationName = $medication['name'];
        $this->quantityCode = $medication['unit'];
        $this->containerUnit = $medication['containerUnit'];
    }

    /**
     * Quantities the medication can be prescribed in: multiples of its packages within the limits of eHealth and
     * of the care plan. Empty for a medication without packages, whose quantity is entered.
     *
     * @param  array{packageQuantities: list<float>, maxQuantity: float|null}|null  $medication
     * @param  float|null  $remainingQuantity  Quantity left in the care plan activity, null when it sets none
     * @return list<float>
     */
    public function quantityOptions(?array $medication, ?float $remainingQuantity): array
    {
        $limits = array_filter([$medication['maxQuantity'] ?? null, $remainingQuantity], static fn(?float $limit): bool => $limit !== null);
        $options = [];

        foreach ($medication['packageQuantities'] ?? [] as $package) {
            $count = $limits === [] ? self::QUANTITY_OPTIONS_LIMIT : (int) floor(round(min($limits) / $package, 6));

            for ($number = 1; $number <= min($count, self::QUANTITY_OPTIONS_LIMIT); $number++) {
                $options[] = round($package * $number, 6);
            }
        }

        $options = array_values(array_unique($options));
        sort($options);

        return $options;
    }

    /**
     * Warnings about the daily dose the doctor has to confirm: it exceeds the maintenance dose or the one of the care plan.
     *
     * @param  array{dailyDosage: float|null}|null  $medication
     * @param  float|null  $plannedDailyAmount  Daily amount of the care plan activity, null when it sets none
     * @return list<string>
     */
    public function doseWarnings(?array $medication, ?float $plannedDailyAmount): array
    {
        $dose = (float) $this->maxDosePerPeriod;
        $dailyDosage = $medication['dailyDosage'] ?? null;

        return array_values(array_filter([
            $dailyDosage !== null && $dose > $dailyDosage
                ? __('care-plan.eprescription_daily_dose_warning', ['name' => $this->medicationName])
                : null,
            $plannedDailyAmount !== null && $dose > $plannedDailyAmount
                ? __('care-plan.eprescription_plan_daily_amount_warning', ['name' => $this->medicationName])
                : null,
        ]));
    }

    /**
     * Rules the draft has to meet to be stored with the medication chosen on the page.
     *
     * @param  list<string>  $programIds  Medical programs the user can prescribe under
     * @param  array{maxQuantity: float|null, maxDailyDosage: float|null, packageQuantities: list<float>, containerVolumes: list<float>}  $medication
     * @param  float|null  $remainingQuantity
     * @param  bool  $isConfirmationRequired  Whether the daily dose has to be confirmed
     * @return array
     */
    public function rulesForStoring(array $programIds, array $medication, ?float $remainingQuantity, bool $isConfirmationRequired): array
    {
        $rules = $this->rulesForSubmission();

        $rules['programId'][] = Rule::in($programIds);
        $rules['containerVolume'][] = Rule::in(array_map(strval(...), $medication['containerVolumes']));
        $rules['quantity'] = [
            ...$rules['quantity'],
            ...($medication['maxQuantity'] === null ? [] : ['max:' . $medication['maxQuantity']]),
            ...($remainingQuantity === null ? [] : ['lte:' . $remainingQuantity]),
        ];

        if ($medication['maxDailyDosage'] !== null) {
            $rules['maxDosePerPeriod'][] = 'max:' . $medication['maxDailyDosage'];
        }

        if ($isConfirmationRequired) {
            $rules['isDoseExcessConfirmed'] = ['accepted'];
        }

        return $rules;
    }

    /**
     * Rules a prescription based on the activity adds to the ones for storing: the medication and the program
     * have to be the ones of the activity.
     *
     * @param  CarePlanActivity  $activity
     * @return array
     */
    public function rulesForActivity(CarePlanActivity $activity): array
    {
        $programId = (string) $activity->programUuid();

        return [
            'medicationId' => ['required', 'uuid', Rule::in([(string) $activity->productUuid()])],
            'programId' => $programId === '' ? ['nullable', 'uuid'] : ['required', Rule::in([$programId])],
        ];
    }

    /**
     * Rules a stored draft has to meet before it is sent to eHealth.
     *
     * @return array
     */
    public function rulesForSubmission(): array
    {
        return [
            ...$this->contextRules(),
            'divisionUuid' => ['required', 'uuid'],
            'intent' => ['required', 'in:order'],
            'category' => ['required', 'in:community'],
            'medicationId' => ['required', 'uuid'],
            'quantityCode' => ['required', 'string'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'containerVolume' => ['nullable', 'numeric'],
            ...$this->programRules(),
            ...$this->periodRules(),
            'signature' => ['required', 'string'],
            'patientInstruction' => ['nullable', 'string'],
            'maxDosePerAdministration' => ['required', 'numeric', 'gt:0', 'lte:maxDosePerPeriod'],
            'maxDosePerPeriod' => ['required', 'numeric', 'gt:0'],
            'isDoseExcessConfirmed' => ['boolean'],
            'note' => ['nullable', 'string'],
            'informWith' => ['nullable', 'uuid'],
        ];
    }

    /**
     * {@inheritDoc}
     * A course is counted in days, so it has no time.
     */
    protected function periodRules(): array
    {
        return [
            'startedAt' => ['required', 'date_format:' . config('app.date_format'), 'after_or_equal:today'],
            'durationDays' => ['required', 'integer', 'min:1', 'max:' . $this->maxDurationDays()],
        ];
    }

    /**
     * Validate the form against the given rules along with the quantity, which depends on the course and the packages.
     *
     * @param  array  $rules
     * @param  list<float>  $packageQuantities
     * @return array
     */
    public function validateWithCourse(array $rules, array $packageQuantities = []): array
    {
        return $this
            ->withValidator(fn(Validator $validator) => $validator->after(
                fn(Validator $validator) => $this->validateQuantity($validator, $packageQuantities),
            ))
            ->validate($rules);
    }

    /**
     * Check that the quantity is enough for the whole course and is a multiple of a package.
     *
     * @param  Validator  $validator
     * @param  list<float>  $packageQuantities
     * @return void
     */
    protected function validateQuantity(Validator $validator, array $packageQuantities): void
    {
        if ($validator->errors()->hasAny(['quantity', 'maxDosePerPeriod', 'durationDays'])) {
            return;
        }

        $quantity = (float) $this->quantity;
        $courseQuantity = round((float) $this->maxDosePerPeriod * (int) $this->durationDays, 6);
        $isMultiple = array_any(
            $packageQuantities,
            static fn(float $package): bool => abs(($quantity / $package) - round($quantity / $package)) < 1e-6,
        );

        if ($packageQuantities !== [] && !$isMultiple) {
            $validator->errors()->add('quantity', __('medication-requests.quantity_not_multiple', [
                'packages' => implode(', ', $packageQuantities),
            ]));
        } elseif ($quantity < $courseQuantity) {
            $validator->errors()->add('quantity', __('medication-requests.quantity_below_course', [
                'quantity' => $courseQuantity,
                'unit' => $this->quantityCode,
            ]));
        }
    }

    /**
     * Localized names of the fields for validation errors.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'medicationId' => __('care-plan.medication'),
            'programId' => __('device-requests.medical_program'),
            'quantity' => __('care-plan.quantity'),
            'containerVolume' => __('medication-requests.container_volume'),
            'startedAt' => __('encounters.eprescription.course_start'),
            'durationDays' => __('medication-requests.duration_days'),
            'signature' => __('medication-requests.signatura'),
            'patientInstruction' => __('referrals.registry.patient_instruction'),
            'maxDosePerAdministration' => __('encounters.eprescription.max_dose_per_administration'),
            'maxDosePerPeriod' => __('encounters.eprescription.max_dose_per_period'),
            'informWith' => __('encounters.eprescription.patient_authentication'),
            'knedp' => __('forms.knedp'),
            'keyContainer' => __('forms.key_container'),
            'password' => __('forms.password'),
        ];
    }

    /**
     * Messages of the rules that need an explanation.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'encounterUuid.required' => __('referrals.encounter_required'),
            'medicationId.required' => __('medication-requests.medication_required'),
            'medicationId.in' => __('medication-requests.activity_medication_mismatch'),
            'quantity.max' => __('medication-requests.quantity_above_maximum', [
                'name' => $this->medicationName,
                'unit' => $this->containerUnit ?: $this->quantityCode,
            ]),
            'quantity.lte' => __('medication-requests.quantity_above_remaining', ['unit' => $this->quantityCode]),
            'maxDosePerPeriod.max' => __('care-plan.eprescription_max_daily_dosage_exceeded', [
                'name' => $this->medicationName,
                'max' => ':max',
                'unit' => $this->quantityCode,
            ]),
            'maxDosePerAdministration.lte' => __('medication-requests.single_dose_above_daily'),
            'isDoseExcessConfirmed.accepted' => __('medication-requests.dose_excess_not_confirmed'),
            'programId.required' => __('referrals.activity_program_mismatch'),
            'programId.in' => __('medication-programs.unavailable'),
            'programId.not_in' => __('referrals.program_requires_care_plan'),
            'requesterEmployeeUuid.required' => __('care-plan.referral_author_unavailable'),
            'requesterLegalEntityUuid.required' => __('care-plan.referral_author_unavailable'),
            'divisionUuid.required' => __('medication-requests.division_required'),
        ];
    }
}
