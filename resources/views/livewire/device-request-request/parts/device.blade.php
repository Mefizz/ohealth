@use('App\Enums\DeviceRequest\CodeType')

<fieldset class="fieldset-card p-4 sm:p-6">
    <legend class="legend">{{ __('device-requests.device') }}</legend>
    <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
        <div class="form-group group">
            <label for="deviceProgram" class="label">{{ __('device-requests.form.program') }}</label>
            <select
                id="deviceProgram"
                class="input-select peer w-full"
                wire:model.live="form.programId"
                @disabled($isInCarePlan)
            >
                <option value="">{{ __('device-requests.form.without_program') }}</option>
                @foreach ($this->programs as $program)
                    <option value="{{ $program['id'] }}">{{ $program['name'] }}</option>
                @endforeach
            </select>
            <x-input-error for="form.programId" />
        </div>

        <div class="form-group group">
            <label for="deviceCodeType" class="label required">{{ __('device-requests.form.device_selection') }}</label>
            <select
                id="deviceCodeType"
                class="input-select peer w-full"
                wire:model.live="form.codeType"
                @disabled($isInCarePlan)
            >
                @foreach ($form->codeTypes() as $codeType)
                    <option value="{{ $codeType }}">{{ CodeType::tryFrom($codeType)?->label() ?? $codeType }}</option>
                @endforeach
            </select>
            <x-input-error for="form.codeType" />
        </div>

        @if (!$isInCarePlan && !$form->isRequestedByModel())
            <div class="form-group group md:col-span-2">
                <label for="deviceType" class="label required">{{ __('device-requests.form.device_type') }}</label>
                <select id="deviceType" class="input-select peer w-full" wire:change="selectType($event.target.value)">
                    <option value="">{{ __('device-requests.form.choose_type') }}</option>
                    @foreach ($this->deviceTypes as $key => $type)
                        <option value="{{ $key }}" @selected($form->deviceSystem . '|' . $form->deviceId === $key)>
                            {{ $type['label'] }} · {{ $type['code'] }}
                        </option>
                    @endforeach
                </select>
            </div>
        @elseif (!$isInCarePlan)
            <div class="form-group group md:col-span-2">
                <label for="deviceSearch" class="label">{{ __('device-requests.form.model_name') }}</label>
                <div class="flex items-center gap-4">
                    <input
                        type="text"
                        id="deviceSearch"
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
                <ul class="max-h-64 space-y-2 overflow-y-auto rounded-lg border border-gray-200 p-3 md:col-span-2 dark:border-gray-600">
                    @foreach ($foundModels as $found)
                        <li wire:key="model-{{ $found['uuid'] }}">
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
                <p class="text-sm text-gray-500 md:col-span-2" role="status">{{ __('device-requests.no_devices') }}</p>
            @endif
        @endif

        @if ($isInCarePlan || $form->isRequestedByModel())
            <div class="form-group group md:col-span-2">
                <label for="deviceName" class="label required">
                    {{ $isInCarePlan ? __('device-requests.form.activity_device') : __('device-requests.form.selected_model') }}
                </label>
                <input
                    type="text"
                    id="deviceName"
                    class="input peer w-full"
                    value="{{ $form->deviceName !== '' ? $form->deviceName : $form->deviceId }}"
                    readonly
                />
            </div>
        @endif
        <x-input-error for="form.deviceId" />
    </div>
</fieldset>
