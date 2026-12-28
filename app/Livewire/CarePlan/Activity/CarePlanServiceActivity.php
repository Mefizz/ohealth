<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Enums\MedicalProgram\Type as MedicalProgramType;
use App\Livewire\CarePlan\Activity\Forms\CarePlanServiceActivityForm;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Drawer of the draft of an activity requesting a service or a group of services.
 */
class CarePlanServiceActivity extends CarePlanActivityFormComponent
{
    public CarePlanServiceActivityForm $form;

    /**
     * Code and name of the requested service.
     *
     * @var string
     */
    #[Locked]
    public string $serviceName = '';

    public bool $showCatalog = false;

    /**
     * Events of the care plan pages and of the service catalog.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'create-care-plan-service-activity' => 'create',
        'edit-care-plan-service-activity' => 'edit',
        'care-plan-service-selected' => 'selectService',
    ];

    /**
     * {@inheritDoc}
     */
    #[Computed]
    public function programs(): array
    {
        return $this->programsOfType(MedicalProgramType::SERVICE);
    }

    /**
     * Request the service chosen in the catalog.
     *
     * @param  array{id: string}  $service
     * @return void
     */
    public function selectService(array $service): void
    {
        $selected = $this->findService((string) ($service['id'] ?? ''));

        if (($selected['request_allowed'] ?? false) !== true) {
            Session::flash('error', __('care-plan.service_selection_unavailable'));

            return;
        }

        $this->form->fillService($selected);
        $this->loadProduct();
        $this->showCatalog = false;
        $this->resetValidation('form.productId');
    }

    /**
     * Render the drawer.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.activity.care-plan-service-activity');
    }

    /**
     * {@inheritDoc}
     */
    protected function draftForm(): CarePlanServiceActivityForm
    {
        return $this->form;
    }

    /**
     * {@inheritDoc}
     */
    protected function resetDraft(): void
    {
        parent::resetDraft();

        $this->reset('serviceName', 'showCatalog');
    }

    /**
     * Load the name of the requested service from the catalog.
     *
     * @return void
     */
    protected function loadProduct(): void
    {
        $service = $this->findService($this->form->productId);

        $this->serviceName = $service === null
            ? __('care-plan.service_name_unavailable')
            : trim($service['code'] . ' ' . $service['name']);
    }

    /**
     * Find the service or the group of services in the catalog.
     *
     * @param  string  $serviceId
     * @return array|null
     */
    protected function findService(string $serviceId): ?array
    {
        return dictionary()->services()->flattened()->firstWhere('id', $serviceId);
    }
}
