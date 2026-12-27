<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity\Forms;

use App\Enums\CarePlanActivityKind;
use App\Models\CarePlan;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * Draft of a care plan activity requesting a service or a group of services.
 */
class CarePlanServiceActivityForm extends CarePlanActivityDraftForm
{
    /**
     * Units services are counted in.
     */
    public const array QUANTITY_CODES = ['PIECE', 'MINUTE'];

    #[Locked]
    public string $quantitySystem = 'SERVICE_UNIT';

    public string $quantityCode = 'PIECE';

    /**
     * {@inheritDoc}
     */
    public function activityKind(): CarePlanActivityKind
    {
        return CarePlanActivityKind::SERVICE_REQUEST;
    }

    /**
     * Request the service or the group of services from the catalog.
     *
     * @param  array{id: string, type: string}  $service
     * @return void
     */
    public function fillService(array $service): void
    {
        $this->productId = $service['id'];
        $this->productType = $service['type'];
    }

    /**
     * {@inheritDoc}
     * The quantity of services is a whole number.
     */
    public function rulesForStoring(CarePlan $carePlan, array $programIds): array
    {
        $rules = parent::rulesForStoring($carePlan, $programIds);

        return [
            ...$rules,
            'quantity' => [...$rules['quantity'], 'integer'],
            'quantityCode' => [...$rules['quantityCode'], Rule::in(self::QUANTITY_CODES)],
        ];
    }
}
