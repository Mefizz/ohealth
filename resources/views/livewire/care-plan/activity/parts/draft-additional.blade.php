@php($goals = $form->goals())

<fieldset class="fieldset">
    <legend class="legend">{{ __('care-plan.additional_info') }}</legend>

    <div class="form-row-3">
        <div class="form-group group">
            <label for="{{ $prefix }}-goal" class="label">{{ __('care-plan.expected_result') }}</label>
            <select id="{{ $prefix }}-goal" class="input-select peer w-full" wire:model="form.goal">
                <option value="">{{ __('care-plan.select_result') }}</option>
                @foreach ($goals as $code => $label)
                    <option value="{{ $code }}" wire:key="{{ $prefix }}-goal-{{ $code }}">{{ $label }}</option>
                @endforeach
            </select>
            <x-input-error for="form.goal" />
            @if ($goals === [])
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('care-plan.expected_result_dictionary_empty') }}
                </p>
            @endif
        </div>
    </div>

    <div class="form-row">
        <label for="{{ $prefix }}-description" class="label">{{ __('care-plan.extended_description') }}</label>
        <textarea
            id="{{ $prefix }}-description"
            class="input peer w-full"
            rows="4"
            placeholder="{{ __('care-plan.description') }}"
            wire:model="form.description"
        ></textarea>
        <x-input-error for="form.description" />
    </div>
</fieldset>
