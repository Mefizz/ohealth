<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequestRequest;

use App\Classes\eHealth\Api\Responses\Collections\DeviceDefinitionDetails;
use App\Classes\eHealth\Api\Responses\Collections\DeviceDefinitionGetMany;
use App\Classes\eHealth\EHealth;
use App\Dto\DeviceDefinition\Prescribed;
use App\Enums\MedicalProgram\Type as MedicalProgramType;
use App\Enums\Person\AuthenticationMethod;
use App\Enums\ResourceType;
use App\Enums\User\Role;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\ClinicalRequest\ClinicalRequestComponent;
use App\Livewire\DeviceRequestRequest\Forms\DeviceRequestDraftForm as Form;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Repositories\MedicalEvents\MedicalEventsRequestStatuses;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Services\Dictionary\MedicationProgramPicker;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Form of a device request issued in an encounter finished today, either separately or under a care plan. Shared by
 * the pages creating the draft and editing it.
 */
abstract class EncounterDeviceRequestRequestComponent extends ClinicalRequestComponent
{
    /**
     * Number of models shown for a search query.
     */
    protected const int FOUND_MODELS_LIMIT = 50;

    /**
     * Highest number of models eHealth returns at once.
     */
    protected const int MODELS_PAGE_SIZE = 300;

    public Form $form;

    /**
     * Name of the model of a device to search by.
     *
     * @var string
     */
    public string $modelQuery = '';

    /**
     * Whether the found models answer the current query.
     *
     * @var bool
     */
    public bool $isModelSearched = false;

    /**
     * Models found by the query, see the properties of Prescribed.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $foundModels = [];

    /**
     * Types, packages and properties of the requested device, null until they are loaded.
     *
     * @var array{types: list<array{system: string, code: string}>, packages: list<array{count: int, unit: string, maxDailyCount: float|null}>, properties: list<array<string, mixed>>}|null
     */
    #[Locked]
    public ?array $device = null;

    /**
     * Store the request mapped from the form as a draft, null when the draft can no longer be changed.
     *
     * @return DeviceRequestRequest|null
     * @throws Throwable
     */
    abstract protected function storeDeviceRequest(): ?DeviceRequestRequest;

    /**
     * Validate the form and keep the request as a local draft.
     *
     * @return void
     */
    abstract public function save(): void;

    /**
     * Store the draft and get it ready to be signed.
     *
     * @return void
     */
    abstract public function prepareSignature(): void;

    /**
     * Active medical programs the user can request devices under.
     *
     * @return list<array{id: string, name: string}>
     */
    #[Computed]
    public function programs(): array
    {
        $programs = dictionary()->medicalPrograms()
            ->where('type', MedicalProgramType::DEVICE->value)
            ->filter(static fn(array $program): bool => $program['device_request_allowed'] ?? true);

        return MedicationProgramPicker::forCurrentUser($programs)
            ->map(static fn(array $program): array => ['id' => $program['id'], 'name' => $program['name']])
            ->values()
            ->all();
    }

    /**
     * Types of devices to choose from, keyed by the dictionary and the code.
     *
     * @return array<string, array{system: string, code: string, label: string}>
     */
    #[Computed]
    public function deviceTypes(): array
    {
        return $this->form->isRequestedByModel() ? [] : $this->form->deviceTypes();
    }

    /**
     * Parameters of the requested device, empty until it is loaded.
     *
     * @return array<string, array<string, mixed>>
     */
    #[Computed]
    public function parameterDefinitions(): array
    {
        return $this->device === null ? [] : $this->form->parameterDefinitions($this->device['types']);
    }

    /**
     * Quantities the device can be requested in under the medical program.
     *
     * @return list<int>
     */
    #[Computed]
    public function quantityOptions(): array
    {
        return $this->form->quantityOptions($this->device, $this->remainingQuantity);
    }

    /**
     * Units the packages of the device are counted in.
     *
     * @return list<string>
     */
    #[Computed]
    public function packageUnits(): array
    {
        return array_values(array_unique(array_column($this->device['packages'] ?? [], 'unit')));
    }

    /**
     * Medical records of the patient the device can be requested because of: names by the types and the UUIDs.
     *
     * @return array<string, array<string, string>>
     */
    #[Computed]
    public function reasons(): array
    {
        return MedicalEventsRepository::deviceRequest()->reasonOptions($this->patient());
    }

    /**
     * Phone number the patient is informed by, empty when the chosen authentication method has none.
     *
     * @return string
     */
    #[Computed]
    public function phoneNumber(): string
    {
        return array_column($this->authMethods, 'phone', 'uuid')[$this->form->informWith] ?? '';
    }

    /**
     * A device request can only be based on an activity eHealth already has.
     *
     * @return bool
     */
    #[Computed]
    public function isNewActivityAllowed(): bool
    {
        return false;
    }

    /**
     * Request the device of the chosen type.
     *
     * @param  string  $key  Dictionary and code of the type
     * @return void
     */
    public function selectType(string $key): void
    {
        if ($this->isBasedOnActivity()) {
            return;
        }

        $this->clearDevice();

        $type = $this->deviceTypes[$key] ?? null;

        if ($type === null) {
            return;
        }

        $this->form->deviceSystem = $type['system'];
        $this->form->deviceId = $type['code'];
        $this->form->deviceName = $type['label'];
        $this->loadDevice();
    }

    /**
     * Find the models the medical program allows to request by their name.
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
                ->filter(fn(array $model): bool => $this->form->isPermitted($model['types']))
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

        if ($model === null || $this->isBasedOnActivity()) {
            Session::flash('error', __('device-requests.validation.model_outside_catalog'));

            return;
        }

        $this->clearDevice();
        $this->form->deviceId = $model['uuid'];
        $this->useModel($model);
        $this->reset('modelQuery', 'foundModels', 'isModelSearched');
        $this->resetValidation();
    }

    /**
     * Get the types, packages and properties of the device, which are not stored with the draft. A type has them only
     * under a medical program, where the quantity depends on the packages of its models.
     *
     * @return void
     */
    public function loadDevice(): void
    {
        if ($this->form->deviceId === '') {
            return;
        }

        if ($this->form->isRequestedByModel()) {
            $this->loadModel();

            return;
        }

        $type = ['system' => $this->form->deviceSystem, 'code' => $this->form->deviceId];
        $models = $this->form->programId === '' ? new DeviceDefinitionGetMany() : $this->fetchModels([
            'classification_type_system' => $type['system'],
            'classification_type_code' => $type['code'],
            'page_size' => self::MODELS_PAGE_SIZE,
        ]);

        if ($models !== null) {
            $this->useDevice([$type], $models->toBase()->map($this->prescribed(...))->all());
        }
    }

    /**
     * Choose the device anew once the way it is requested is changed.
     *
     * @return void
     */
    public function updatedFormCodeType(): void
    {
        $this->clearDevice();
        $this->reset('modelQuery', 'foundModels', 'isModelSearched');
    }

    /**
     * Choose the device anew under another medical program, since every program has its own devices.
     *
     * @return void
     */
    public function updatedFormProgramId(): void
    {
        parent::updatedFormProgramId();

        $this->form->fillCodeType();
        $this->form->fitPeriodIntoProgram();
        $this->updatedFormCodeType();
    }

    /**
     * Ask to confirm the phone number of another authentication method again.
     *
     * @return void
     */
    public function updatedFormInformWith(): void
    {
        $this->form->confirmedPhone = '';
    }

    /**
     * Add a medical record the device is requested because of.
     *
     * @return void
     */
    public function addReason(): void
    {
        $this->form->reasonReference[] = ['uuid' => '', 'type' => ResourceType::CONDITION->value];
    }

    /**
     * Remove the medical record from the reasons.
     *
     * @param  int  $index
     * @return void
     */
    public function removeReason(int $index): void
    {
        unset($this->form->reasonReference[$index]);
        $this->form->reasonReference = array_values($this->form->reasonReference);
        $this->resetValidation();
    }

    /**
     * Keep the phone number the patient has confirmed.
     *
     * @return void
     */
    public function confirmPhoneNumber(): void
    {
        $this->form->confirmedPhone = $this->phoneNumber;
        $this->resetValidation('form.confirmedPhone');
    }

    /**
     * Tell the user how to change the phone number the patient has not confirmed.
     *
     * @return void
     */
    public function refusePhoneNumber(): void
    {
        $this->form->confirmedPhone = '';
        Session::flash('error', __('device-requests.validation.phone_confirmation_required'));
    }

    /**
     * {@inheritDoc}
     */
    protected function documentAbility(): string
    {
        return 'createDeviceRequest';
    }

    /**
     * Form of the draft.
     *
     * @return Form
     */
    protected function draftForm(): Form
    {
        return $this->form;
    }

    /**
     * {@inheritDoc}
     * A device request is issued on the day the encounter is finished by the doctor or the specialist who performed it.
     */
    protected function eligibleEncounters(): Builder
    {
        $prescribers = Employee::forUserInLegalEntity(Auth::user(), legalEntity())
            ->whereIn('employee_type', [Role::DOCTOR->value, Role::SPECIALIST->value])
            ->pluck('uuid');

        return $this->encountersFinishedToday()->whereHas(
            'performer',
            static fn(Builder $performer): Builder => $performer->whereIn('value', $prescribers),
        );
    }

    /**
     * Request the device of the chosen activity.
     *
     * @param  CarePlanActivity  $activity
     * @return void
     */
    protected function fillFromActivity(CarePlanActivity $activity): void
    {
        $this->form->fillFromActivity($activity);
        $this->device = null;
        $this->loadDevice();
    }

    /**
     * Quantity of the activity taken by its other device requests, drafts included.
     *
     * @param  CarePlanActivity  $activity
     * @return float
     */
    protected function issuedQuantity(CarePlanActivity $activity): float
    {
        return MedicalEventsRepository::deviceRequest()->issuedCarePlanQuantity(
            $activity->uuid,
            MedicalEventsRequestStatuses::EXCLUDED_FROM_RESERVED_SUM,
            $this->form->uuid === '' ? null : $this->form->uuid,
        );
    }

    /**
     * Whether the device is set by the chosen activity.
     *
     * @return bool
     */
    protected function isBasedOnActivity(): bool
    {
        return $this->form->basedOn !== [];
    }

    /**
     * Inform the patient by an SMS unless the patient has no such authentication method.
     *
     * @return void
     */
    protected function chooseAuthMethod(): void
    {
        $method = array_find(
            $this->authMethods,
            static fn(array $method): bool => $method['type'] === AuthenticationMethod::OTP->value,
        ) ?? ($this->authMethods[0] ?? null);

        $this->form->informWith = $method['uuid'] ?? '';
    }

    /**
     * Forget the chosen device along with the values that depend on it.
     *
     * @return void
     */
    protected function clearDevice(): void
    {
        $this->device = null;
        $this->form->reset('deviceSystem', 'deviceId', 'deviceName', 'quantity', 'quantityCode', 'parameterValues', 'parameter');
        $this->resetValidation();
    }

    /**
     * Get the requested model. Its conditions of the medical program are returned only by the search, which needs its name.
     *
     * @return void
     */
    protected function loadModel(): void
    {
        $name = $this->form->deviceName;

        if ($name === '' || $this->form->programId === '') {
            $model = $this->fetchModel();

            if ($model === null || $this->form->programId === '') {
                if ($model !== null) {
                    $this->useModel($model);
                }

                return;
            }

            $name = $model['name'];
        }

        $models = $this->fetchModels(['name' => $name, 'page_size' => self::MODELS_PAGE_SIZE]);
        $details = $models?->first(fn(DeviceDefinitionDetails $details): bool => $details->get('id') === $this->form->deviceId);

        if ($details !== null) {
            $this->useModel($this->prescribed($details));
        } elseif ($models !== null) {
            Session::flash('error', __('device-requests.validation.model_outside_catalog'));
        }
    }

    /**
     * Request the model.
     *
     * @param  array<string, mixed>  $model  See the properties of Prescribed
     * @return void
     */
    protected function useModel(array $model): void
    {
        if (!$model['isActive']) {
            Session::flash('error', __('device-requests.validation.model_inactive'));

            return;
        }

        $this->form->deviceName = $model['name'];
        $this->useDevice($model['types'], [$model], $model['properties']);
    }

    /**
     * Keep what the request of the device depends on. The packages are the ones the medical program pays for.
     *
     * @param  list<array{system: string, code: string}>  $types
     * @param  list<array<string, mixed>>  $models  See the properties of Prescribed
     * @param  list<array<string, mixed>>  $properties
     * @return void
     */
    protected function useDevice(array $types, array $models, array $properties = []): void
    {
        $packages = [];

        foreach ($models as $model) {
            if ($model['package'] !== null && ($this->form->programId === '' || $model['isPaidByProgram'])) {
                $packages[] = [...$model['package'], 'maxDailyCount' => $model['maxDailyCount']];
            }
        }

        $this->device = [
            'types' => $types,
            'packages' => array_values(array_unique($packages, SORT_REGULAR)),
            'properties' => $properties,
        ];
        unset($this->parameterDefinitions, $this->packageUnits, $this->quantityOptions);

        $this->form->parameterValues = array_intersect_key($this->form->parameterValues, $this->parameterDefinitions);

        if ($this->form->quantityCode === '' && $this->form->programId !== '') {
            $this->form->quantityCode = $this->packageUnits[0] ?? '';
        }
    }

    /**
     * Get the requested model by its UUID, null when eHealth does not return it.
     *
     * @return array<string, mixed>|null
     */
    protected function fetchModel(): ?array
    {
        try {
            $details = EHealth::deviceDefinition()->getById($this->form->deviceId)->validate();

            return $this->prescribed($details);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting a device definition', __('device-requests.devices_unavailable'));
        } catch (ValidationException $exception) {
            $this->handleOperationErrors(
                $exception,
                'Device definition returned by eHealth is not valid',
                __('device-requests.devices_unavailable'),
            );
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
        } catch (ValidationException $exception) {
            $this->handleOperationErrors(
                $exception,
                'Device definitions returned by eHealth are not valid',
                __('device-requests.devices_unavailable'),
            );
        }

        return null;
    }

    /**
     * Values a request of the model is limited by.
     *
     * @param  DeviceDefinitionDetails  $details
     * @return array<string, mixed>
     */
    protected function prescribed(DeviceDefinitionDetails $details): array
    {
        return get_object_vars(objectMapper()->map($details, Prescribed::class));
    }

    /**
     * Rules the form has to meet to be stored as a draft.
     *
     * @param  CarePlanActivity|null  $activity  Activity the device request is based on
     * @return array
     */
    protected function rulesForStoring(?CarePlanActivity $activity): array
    {
        $rules = $this->form->rulesForStoring(
            array_column($this->programs, 'id'),
            $this->parameterDefinitions,
            $this->quantityOptions,
            $this->remainingQuantity,
            $this->form->reasonReference === [] ? [] : $this->reasons,
            $this->phoneNumber,
        );

        return $activity === null ? $rules : [...$rules, ...$this->form->rulesForActivity($activity)];
    }

    /**
     * Validate the form and store the draft, flashing the reason when it is not stored.
     *
     * @return DeviceRequestRequest|null
     */
    protected function storeDraft(): ?DeviceRequestRequest
    {
        $activity = $this->isInCarePlan ? $this->findActivity() : null;
        $refusal = match (true) {
            $this->isInCarePlan && $activity === null => __('referrals.activity_required'),
            $this->form->deviceId === '' => __('device-requests.choose_device'),
            $this->eligibleEncounters()->whereKey($this->encounterId)->doesntExist()
                => __('device-requests.validation.encounter_unavailable'),
            default => null,
        };

        if ($refusal !== null) {
            Session::flash('error', $refusal);

            return null;
        }

        if ($this->device === null) {
            $this->loadDevice();
        }

        if ($this->device === null) {
            return null;
        }

        $this->remainingQuantity = $activity === null ? null : $this->remainingQuantity($activity);
        $this->form->authType = array_column($this->authMethods, 'type', 'uuid')[$this->form->informWith] ?? $this->form->authType;
        unset($this->quantityOptions);

        try {
            $this->form->validateWithDevice($this->rulesForStoring($activity), $this->device, $this->parameterDefinitions);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return null;
        }

        try {
            $request = $this->storeDeviceRequest();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store device request draft');

            return null;
        }

        if ($request === null) {
            Session::flash('error', __('device-requests.draft_not_editable'));
        }

        return $request;
    }

    /**
     * Render the form of the device request.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.device-request-request.device-request-request-form');
    }
}
