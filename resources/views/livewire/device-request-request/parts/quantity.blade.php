<fieldset class="fieldset-card p-4 sm:p-6">
    <legend class="legend">{{ __('device-requests.quantity_period') }}</legend>
    <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
        <div class="form-group group">
            <x-forms.date
                id="deviceStartDate"
                wire:model.live="form.startedAt"
                datepicker-autohide
                datepicker-format="{{ frontendDateFormat() }}"
                datepicker-min-date="{{ today()->format(config('app.date_format')) }}"
                :label="__('device-requests.start_date')"
                error="form.startedAt"
            />
        </div>
        <div class="form-group group">
            <x-forms.time
                id="deviceStartTime"
                wire:model="form.startTime"
                :label="__('device-requests.start_time')"
                error="form.startTime"
            />
        </div>
        <div class="form-group group">
            <x-forms.date
                id="deviceEndDate"
                wire:model.live="form.endedAt"
                datepicker-autohide
                datepicker-format="{{ frontendDateFormat() }}"
                datepicker-min-date="{{ today()->format(config('app.date_format')) }}"
                :label="__('device-requests.end_date')"
                error="form.endedAt"
            />
        </div>
        <div class="form-group group">
            <x-forms.time
                id="deviceEndTime"
                wire:model="form.endTime"
                :label="__('device-requests.end_time')"
                error="form.endTime"
            />
        </div>

        <div class="form-group group">
            <label for="deviceQuantityUnit" class="label">{{ __('device-requests.form.unit') }}</label>
            <select
                id="deviceQuantityUnit"
                class="input-select peer w-full"
                wire:model.live="form.quantityCode"
                @disabled($isInCarePlan && $remainingQuantity !== null)
            >
                <option value="">{{ __('device-requests.form.choose_unit') }}</option>
                @foreach ($form->quantityUnits() as $code => $label)
                    @if ($form->programId === '' || $this->packageUnits === [] || in_array((string) $code, $this->packageUnits, true))
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endif
                @endforeach
            </select>
            <x-input-error for="form.quantityCode" />
        </div>
        <div class="form-group group">
            @if ($form->programId !== '')
                <label for="deviceQuantity" class="label required">{{ __('device-requests.form.package_quantity') }}</label>
                <select id="deviceQuantity" class="input-select peer w-full" wire:model="form.quantity">
                    <option value="">{{ __('device-requests.form.choose_quantity') }}</option>
                    @foreach ($this->quantityOptions as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-gray-500">{{ __('device-requests.form.quantity_hint') }}</p>
            @else
                <label for="deviceQuantity" class="label">
                    {{ $isInCarePlan ? __('device-requests.quantity') : __('device-requests.form.optional_quantity') }}
                </label>
                <input
                    type="number"
                    id="deviceQuantity"
                    min="1"
                    step="1"
                    class="input peer w-full"
                    wire:model="form.quantity"
                />
            @endif
            <x-input-error for="form.quantity" />
        </div>

        <div class="form-group group md:col-span-2">
            <label for="deviceNote" class="label">{{ __('device-requests.labels.note') }}</label>
            <textarea id="deviceNote" rows="3" class="textarea w-full" wire:model="form.note"></textarea>
            <x-input-error for="form.note" />
        </div>
    </div>
</fieldset>
