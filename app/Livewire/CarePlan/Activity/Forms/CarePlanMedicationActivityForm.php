<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity\Forms;

use App\Dto\DosageInstruction\Ehealth as DosageInstructionEhealth;
use App\Enums\CarePlanActivityKind;
use App\Enums\ResourceType;
use App\Models\CarePlan;
use App\Services\Dictionary\MedicationProgramPicker;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * Draft of a care plan activity requesting a medication, which always has a medical program.
 */
class CarePlanMedicationActivityForm extends CarePlanActivityDraftForm
{
    public string $programId = MedicationProgramPicker::DEFAULT_ID;

    #[Locked]
    public string $quantitySystem = DosageInstructionEhealth::UNIT_SYSTEM;

    /**
     * Unit of the medication the quantity and the daily amount are counted in.
     *
     * @var string
     */
    #[Locked]
    public string $quantityCode = '';

    /**
     * Quantity of the medication the patient takes a day.
     *
     * @var int|float|string|null
     */
    public int|float|string|null $dailyAmount = null;

    /**
     * {@inheritDoc}
     */
    public function activityKind(): CarePlanActivityKind
    {
        return CarePlanActivityKind::MEDICATION_REQUEST;
    }

    /**
     * {@inheritDoc}
     */
    public function plannedDailyAmount(): int|float|string|null
    {
        return $this->dailyAmount;
    }

    /**
     * Request the medication in the quantity of its smallest package, forgetting the daily amount of the previous one.
     *
     * @param  array{uuid: string, unit: string, packageQuantities: list<float>}  $medication
     * @return void
     */
    public function fillMedication(array $medication): void
    {
        $this->productId = $medication['uuid'];
        $this->productType = ResourceType::MEDICATION->value;
        $this->quantityCode = $medication['unit'];
        $this->quantity = $medication['packageQuantities'][0] ?? 1;
        $this->dailyAmount = null;
    }

    /**
     * Forget the requested medication, since every medical program has its own ones.
     *
     * @return void
     */
    public function clearMedication(): void
    {
        $this->reset('productId', 'productType', 'quantityCode', 'quantity', 'dailyAmount');
    }

    /**
     * {@inheritDoc}
     */
    public function rulesForStoring(CarePlan $carePlan, array $programIds): array
    {
        $rules = parent::rulesForStoring($carePlan, $programIds);

        return [
            ...$rules,
            'programId' => ['required', ...$rules['programId']],
            'dailyAmount' => ['required', 'numeric', 'gt:0'],
        ];
    }

    /**
     * Rules the chosen medication adds: it has to be available under the medical program, and the quantity has to be
     * a multiple of one of its packages.
     *
     * @param  array{uuid: string, packageQuantities: list<float>}|null  $medication  Null when eHealth does not return it
     * @return array
     */
    public function rulesForMedication(?array $medication): array
    {
        return [
            'productId' => [Rule::in([$medication['uuid'] ?? null])],
            'quantity' => [$this->multipleOf($medication['packageQuantities'] ?? [])],
        ];
    }

    /**
     * Refuse a quantity that is not a multiple of any package.
     *
     * @param  list<float>  $packageQuantities
     * @return Closure(string, mixed, Closure): void
     */
    protected function multipleOf(array $packageQuantities): Closure
    {
        return static function (string $attribute, mixed $quantity, Closure $fail) use ($packageQuantities): void {
            $isMultiple = array_any(
                $packageQuantities,
                static fn(float $package): bool => abs(((float) $quantity / $package) - round((float) $quantity / $package)) < 1e-6,
            );

            if ($packageQuantities !== [] && !$isMultiple) {
                $fail(__('medication-requests.quantity_not_multiple', ['packages' => implode(', ', $packageQuantities)]));
            }
        };
    }

    /**
     * {@inheritDoc}
     */
    protected function validationAttributes(): array
    {
        return [
            ...parent::validationAttributes(),
            'productId' => __('care-plan.medication'),
            'dailyAmount' => __('care-plan.daily_amount'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function messages(): array
    {
        return [
            ...parent::messages(),
            'productId.required' => __('medication-requests.medication_required'),
            'productId.in' => __('care-plan.medication_not_available_for_program'),
        ];
    }
}
