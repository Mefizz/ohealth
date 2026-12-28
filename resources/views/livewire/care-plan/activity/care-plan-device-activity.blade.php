@use('App\Enums\DeviceRequest\CodeType')

<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <x-dialog-drawer
        id="care-plan-device-activity-drawer"
        x-model="$wire.showDrawer"
        maxWidth="4/5"
        zIndex="40"
        overlayWidth="100%"
        onCloseClick="$wire.showDrawer = false"
    >
        <x-slot name="title">
            <x-ehealth-marker />
            {{ $activityId === null ? __('care-plan.new_medical_device_prescription') : __('care-plan.edit_medical_device_prescription') }}
        </x-slot>

        @if ($showDrawer)
            <form wire:submit="save">
                <fieldset class="fieldset">
                    <legend class="legend">{{ __('care-plan.main_data') }}</legend>
                    @if ($this->contractedPrograms === [])
                        <p class="mb-6 text-sm text-gray-500 dark:text-gray-400" role="status">
                            {{ __('care-plan.device_program_participation_sync_hint') }}
                        </p>
                    @endif

                    <div class="form-row-2">
                        <div class="form-group group">
                            <label for="care-plan-device-activity-program" class="label">{{ __('care-plan.program') }}</label>
                            <select
                                id="care-plan-device-activity-program"
                                class="input-select peer"
                                wire:model.live="form.programId"
                            >
                                <option value="">{{ __('forms.select') }}</option>
                                @foreach ($this->programs as $programId => $programName)
                                    <option value="{{ $programId }}" wire:key="care-plan-device-activity-program-{{ $programId }}">
                                        {{ $programName }}
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error for="form.programId" />
                        </div>
                        <div class="form-group group">
                            <label for="care-plan-device-activity-code-type" class="label required">
                                {{ __('device-requests.form.device_selection') }}
                            </label>
                            <select
                                id="care-plan-device-activity-code-type"
                                class="input-select peer"
                                wire:model.live="form.codeType"
                            >
                                @foreach ($form->codeTypes() as $codeType)
                                    <option value="{{ $codeType }}" wire:key="care-plan-device-activity-code-type-{{ $codeType }}">
                                        {{ CodeType::tryFrom($codeType)?->label() ?? $codeType }}
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error for="form.codeType" />
                        </div>
                    </div>

                    @if ($form->isRequestedByModel())
                        <div class="form-row">
                            <label for="care-plan-device-activity-search" class="label">{{ __('device-requests.form.model_name') }}</label>
                            <div class="flex items-center gap-4">
                                <input
                                    type="text"
                                    id="care-plan-device-activity-search"
                                    class="input peer w-full"
                                    wire:model="modelQuery"
                                    wire:keydown.enter.prevent="searchModels"
                                />
                                <button
                                    type="button"
                                    class="button-primary shrink-0"
                                    wire:click="searchModels"
                                    wire:loading.attr="disabled"
                                    wire:target="searchModels"
                                >
                                    {{ __('device-requests.form.search_models') }}
                                </button>
                            </div>
                        </div>

                        @if ($foundModels !== [])
                            <ul class="mb-6 max-h-64 space-y-2 overflow-y-auto rounded-lg border border-gray-200 p-3 dark:border-gray-600">
                                @foreach ($foundModels as $found)
                                    <li wire:key="care-plan-device-activity-found-{{ $found['uuid'] }}">
                                        <button
                                            type="button"
                                            class="w-full rounded-md border border-gray-200 px-3 py-2 text-left text-sm hover:border-blue-300 dark:border-gray-600 dark:text-gray-100"
                                            wire:click="selectModel('{{ $found['uuid'] }}')"
                                        >
                                            <span class="block font-medium">{{ $found['name'] }}</span>
                                            @if ($found['modelNumber'])
                                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $found['modelNumber'] }}</span>
                                            @endif
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @elseif ($isModelSearched)
                            <p class="mb-6 text-sm text-gray-500 dark:text-gray-400" role="status">{{ __('device-requests.no_devices') }}</p>
                        @endif

                        <div class="form-row">
                            <label for="care-plan-device-activity-model" class="label required">{{ __('device-requests.form.selected_model') }}</label>
                            <input
                                type="text"
                                id="care-plan-device-activity-model"
                                class="input peer w-full"
                                value="{{ $device['name'] ?? $form->productId }}"
                                readonly
                            />
                            <x-input-error for="form.productId" />
                        </div>
                    @else
                        <div class="form-row">
                            <label for="care-plan-device-activity-type" class="label required">{{ __('device-requests.form.device_type') }}</label>
                            <select
                                id="care-plan-device-activity-type"
                                class="input-select peer w-full"
                                wire:change="selectType($event.target.value)"
                            >
                                <option value="">{{ __('device-requests.form.choose_type') }}</option>
                                @foreach ($form->deviceTypes() as $key => $type)
                                    <option
                                        value="{{ $key }}"
                                        wire:key="care-plan-device-activity-type-{{ $key }}"
                                        @selected($form->productSystem . '|' . $form->productId === $key)
                                    >
                                        {{ $type['label'] }} · {{ $type['code'] }}
                                    </option>
                                @endforeach
                            </select>
                            <x-input-error for="form.productId" />
                        </div>
                    @endif

                    <div class="form-row-2">
                        @include('livewire.care-plan.activity.parts.draft-period', ['prefix' => 'care-plan-device-activity', 'isLive' => true])
                    </div>
                    <div class="form-row-2">
                        <div class="form-group group">
                            <label for="care-plan-device-activity-unit" class="label">{{ __('care-plan.activity_fields.quantity_unit') }}</label>
                            <select
                                id="care-plan-device-activity-unit"
                                class="input-select peer"
                                wire:model.live="form.quantityCode"
                            >
                                @foreach ($form->quantityUnits($device) as $code => $label)
                                    <option value="{{ $code }}" wire:key="care-plan-device-activity-unit-{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <x-input-error for="form.quantityCode" />
                        </div>
                        <div class="form-group group">
                            <label
                                for="care-plan-device-activity-quantity"
                                class="label @if ($form->programId !== '' || $form->isRequestedByModel()) required @endif"
                            >
                                {{ __('care-plan.quantity') }}
                            </label>
                            @if ($form->programId !== '')
                                <select id="care-plan-device-activity-quantity" class="input-select peer" wire:model="form.quantity">
                                    <option value="">{{ __('device-requests.form.choose_quantity') }}</option>
                                    @foreach ($this->quantityOptions as $option)
                                        <option value="{{ $option }}" wire:key="care-plan-device-activity-quantity-{{ $option }}">{{ $option }}</option>
                                    @endforeach
                                </select>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('care-plan.device_quantity_hint') }}</p>
                            @else
                                <input
                                    type="number"
                                    id="care-plan-device-activity-quantity"
                                    min="1"
                                    step="1"
                                    class="input peer w-full"
                                    wire:model="form.quantity"
                                />
                            @endif
                            <x-input-error for="form.quantity" />
                        </div>
                    </div>
                </fieldset>

                @include('livewire.care-plan.activity.parts.draft-reasons', ['prefix' => 'care-plan-device-activity'])
                @include('livewire.care-plan.activity.parts.draft-additional', ['prefix' => 'care-plan-device-activity'])
                @include('livewire.care-plan.activity.parts.draft-actions')
            </form>
        @endif
    </x-dialog-drawer>
</div>
