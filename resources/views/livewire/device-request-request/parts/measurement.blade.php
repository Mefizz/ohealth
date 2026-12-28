<div class="mb-2 flex items-start gap-4">
    <div class="flex-1">
        <input
            type="number"
            id="{{ $inputId }}"
            step="any"
            class="input peer w-full"
            placeholder="{{ $label }}"
            aria-label="{{ $parameter['label'] }}: {{ $label }}"
            wire:model="{{ $field }}.value"
        />
        <x-input-error for="{{ $field }}.value" />
    </div>
    <div class="flex-1">
        <select
            class="input-select peer w-full"
            aria-label="{{ $parameter['label'] }}: {{ __('device-requests.form.unit') }}"
            wire:model="{{ $field }}.code"
        >
            <option value="">{{ __('device-requests.form.choose_unit') }}</option>
            @foreach ($form->measurementUnits() as $code => $unit)
                <option value="{{ $code }}">{{ $unit }}</option>
            @endforeach
        </select>
        <x-input-error for="{{ $field }}.code" />
    </div>
</div>
