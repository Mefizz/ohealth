<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Classes\eHealth\Api\Responses\Collections\DeviceDefinitionDetails;
use App\Classes\eHealth\Api\Responses\Collections\DeviceDefinitionGetMany;
use App\Classes\eHealth\EHealth;
use App\Dto\DeviceDefinition\Prescribed;
use App\Enums\JobStatus;
use App\Enums\MedicalProgram\Type as MedicalProgramType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\CarePlan\Activity\Forms\CarePlanDeviceActivityForm;
use App\Models\CarePlan;
use App\Models\Contracts\Contract;
use App\Models\LegalEntity;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Drawer of the draft of an activity requesting a device.
 */
class CarePlanDeviceActivity extends CarePlanActivityFormComponent
{
    /**
     * Number of models shown for a search query.
     */
    protected const int FOUND_MODELS_LIMIT = 20;

    /**
     * Number of models requested to get the packages of a type or to find a model by its name.
     */
    protected const int MODELS_PAGE_SIZE = 300;

    public CarePlanDeviceActivityForm $form;

    /**
     * Name of the model to search by.
     *
     * @var string
     */
    public string $modelQuery = '';

    /**
     * Whether the found models answer the current query.
     *
     * @var bool
     */
    #[Locked]
    public bool $isModelSearched = false;

    /**
     * Models found by the query, see the properties of Prescribed.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $foundModels = [];

    /**
     * Name, types and packages of the requested device, null until they are loaded.
     *
     * @var array{name: string, types: list<array{system: string, code: string}>, packages: list<array{count: int, unit: string, maxDailyCount: float|null}>}|null
     */
    #[Locked]
    public ?array $device = null;

    /**
     * Events of the care plan pages.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'create-care-plan-device-activity' => 'create',
        'edit-care-plan-device-activity' => 'edit',
    ];

    /**
     * {@inheritDoc}
     * Only the programs of the contracts are offered once the contracts of the legal entity are synchronized.
     */
    #[Computed]
    public function programs(): array
    {
        $programs = $this->programsOfType(MedicalProgramType::DEVICE);

        return $this->contractedPrograms === []
            ? $programs
            : array_intersect_key($programs, array_flip($this->contractedPrograms));
    }

    /**
     * Medical programs of the contracts of the legal entity, empty until the contracts are synchronized.
     *
     * @return list<string>
     */
    #[Computed]
    public function contractedPrograms(): array
    {
        return legalEntity()->getEntityStatus(LegalEntity::ENTITY_CONTRACT) === JobStatus::COMPLETED
            ? Contract::verifiedOf(legalEntity()->id)->get()->flatMap->medicalPrograms->unique()->values()->all()
            : [];
    }

    /**
     * Quantities the device can be planned in under the medical program.
     *
     * @return list<int>
     */
    #[Computed]
    public function quantityOptions(): array
    {
        return $this->form->quantityOptions($this->device);
    }

    /**
     * Request the device of the type.
     *
     * @param  string  $key  Dictionary and code of the type
     * @return void
     */
    public function selectType(string $key): void
    {
        $this->clearDevice();

        $type = $this->form->deviceTypes()[$key] ?? null;

        if ($type !== null && !$this->form->isRequestedByModel()) {
            $this->form->fillType($type);
            $this->loadProduct();
        }
    }

    /**
     * Find the models that can be requested by their name.
     *
     * @return void
     */
    public function searchModels(): void
    {
        $this->reset('foundModels', 'isModelSearched');

        if (mb_strlen(trim($this->modelQuery)) < 2) {
            Session::flash('error', __('device-requests.query_too_short'));

            return;
        }

        $models = $this->fetchModels(['name' => trim($this->modelQuery), 'page_size' => self::FOUND_MODELS_LIMIT]);

        if ($models !== null) {
            $this->isModelSearched = true;
            $this->foundModels = $models->toBase()
                ->map($this->prescribed(...))
                ->filter(fn(array $model): bool => $this->form->isPermitted($model['types'])
                    && ($this->form->programId === '' || $model['isPlannable']))
                ->values()
                ->all();
        }
    }

    /**
     * Request the model found by the query.
     *
     * @param  string  $modelId
     * @return void
     */
    public function selectModel(string $modelId): void
    {
        $model = array_find($this->foundModels, static fn(array $found): bool => $found['uuid'] === $modelId);

        if ($model === null || !$this->form->isRequestedByModel()) {
            Session::flash('error', __('device-requests.validation.model_outside_catalog'));

            return;
        }

        $this->clearDevice();
        $this->form->fillModel($model['uuid']);
        $this->useDevice($model['name'], $model['types'], [$model]);
    }

    /**
     * Choose the device anew once the way it is requested is changed.
     *
     * @return void
     */
    public function updatedFormCodeType(): void
    {
        $this->clearDevice();
    }

    /**
     * Choose the device anew under another medical program, since every program has its own devices.
     *
     * @return void
     */
    public function updatedFormProgramId(): void
    {
        $this->form->fillCodeType();
        $this->clearDevice();
    }

    /**
     * Render the drawer.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.activity.care-plan-device-activity');
    }

    /**
     * {@inheritDoc}
     */
    protected function draftForm(): CarePlanDeviceActivityForm
    {
        return $this->form;
    }

    /**
     * {@inheritDoc}
     */
    protected function resetDraft(): void
    {
        parent::resetDraft();

        $this->reset('modelQuery', 'foundModels', 'isModelSearched', 'device');
    }

    /**
     * Forget the chosen device and the search for it.
     *
     * @return void
     */
    protected function clearDevice(): void
    {
        $this->reset('modelQuery', 'foundModels', 'isModelSearched', 'device');
        $this->form->clearDevice();
        $this->resetValidation();
    }

    /**
     * Load the packages of the requested device. A type has them only under a medical program, where the quantity
     * depends on the packages of its models.
     *
     * @return void
     */
    protected function loadProduct(): void
    {
        if ($this->form->isRequestedByModel()) {
            $this->loadModel();

            return;
        }

        $type = ['system' => $this->form->productSystem, 'code' => $this->form->productId];
        $models = $this->form->programId === '' ? new DeviceDefinitionGetMany() : $this->fetchModels([
            'classification_type_system' => $type['system'],
            'classification_type_code' => $type['code'],
            'page_size' => self::MODELS_PAGE_SIZE,
        ]);

        if ($models !== null) {
            $name = $this->form->deviceTypes()[$type['system'] . '|' . $type['code']]['label'] ?? $type['code'];
            $this->useDevice($name, [$type], $models->toBase()->map($this->prescribed(...))->all());
        }
    }

    /**
     * Load the requested model. Its conditions of the medical program are returned only by the search by its name.
     *
     * @return void
     */
    protected function loadModel(): void
    {
        $model = $this->fetchModel();

        if ($model !== null && $this->form->programId !== '') {
            $details = $this->fetchModels(['name' => $model['name'], 'page_size' => self::MODELS_PAGE_SIZE])
                ?->first(fn(DeviceDefinitionDetails $details): bool => $details->get('id') === $this->form->productId);
            $model = $details === null ? null : $this->prescribed($details);
        }

        if ($model !== null && $model['isActive']) {
            $this->useDevice($model['name'], $model['types'], [$model]);
        } elseif (!Session::has('error')) {
            Session::flash('error', __('device-requests.validation.model_outside_catalog'));
        }
    }

    /**
     * Keep what the request of the device depends on. The packages are the ones the medical program allows to plan.
     *
     * @param  string  $name
     * @param  list<array{system: string, code: string}>  $types
     * @param  list<array<string, mixed>>  $models  See the properties of Prescribed
     * @return void
     */
    protected function useDevice(string $name, array $types, array $models): void
    {
        $packages = [];

        foreach ($models as $model) {
            if ($model['package'] !== null && ($this->form->programId === '' || $model['isPlannable'])) {
                $packages[] = [...$model['package'], 'maxDailyCount' => $model['maxPlannedDailyCount']];
            }
        }

        $this->device = [
            'name' => $name,
            'types' => $types,
            'packages' => array_values(array_unique($packages, SORT_REGULAR)),
        ];
        $this->form->fillQuantity($this->device);
    }

    /**
     * {@inheritDoc}
     * The device is requested from eHealth again when it could not be loaded with the draft.
     */
    protected function rulesForStoring(CarePlan $carePlan): array
    {
        if ($this->device === null && $this->form->productId !== '') {
            $this->loadProduct();
        }

        return [...parent::rulesForStoring($carePlan), ...$this->form->rulesForDevice($this->device)];
    }

    /**
     * Get the requested model by its UUID, null when eHealth does not return it.
     *
     * @return array<string, mixed>|null
     */
    protected function fetchModel(): ?array
    {
        try {
            $details = EHealth::deviceDefinition()->getById($this->form->productId)->validate();

            return $this->prescribed($details);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting a device definition', __('device-requests.devices_unavailable'));
        } catch (ValidationException) {
            Session::flash('error', __('device-requests.devices_unavailable'));
        }

        return null;
    }

    /**
     * Get active models of devices of the chosen medical program, null when eHealth does not return them.
     *
     * @param  array<string, mixed>  $filters
     * @return DeviceDefinitionGetMany|null
     */
    protected function fetchModels(array $filters): ?DeviceDefinitionGetMany
    {
        try {
            return EHealth::deviceDefinition()->getMany([
                ...$filters,
                ...($this->form->programId === '' ? [] : ['medical_program_id' => $this->form->programId]),
                'is_active' => 'true',
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting device definitions', __('device-requests.devices_unavailable'));
        } catch (ValidationException) {
            Session::flash('error', __('device-requests.devices_unavailable'));
        }

        return null;
    }

    /**
     * Values the quantity of the model is limited by.
     *
     * @param  DeviceDefinitionDetails  $details
     * @return array<string, mixed>
     */
    protected function prescribed(DeviceDefinitionDetails $details): array
    {
        return get_object_vars(objectMapper()->map($details, Prescribed::class));
    }
}
