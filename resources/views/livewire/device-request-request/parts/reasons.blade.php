<fieldset class="fieldset-card space-y-4 p-4 sm:p-6">
    <legend class="legend">{{ __('device-requests.form.reasons') }}</legend>
    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('device-requests.form.reason_hint') }}</p>
    @foreach ($form->reasonReference as $index => $reason)
        <div
            wire:key="reason-{{ $index }}-{{ $reason['type'] }}"
            class="grid items-start gap-4 md:grid-cols-[1fr_2fr_auto]"
        >
            <div class="form-group group">
                <label for="deviceReasonType{{ $index }}" class="label required">{{ __('device-requests.form.reason_type') }}</label>
                <select
                    id="deviceReasonType{{ $index }}"
                    class="input-select peer w-full"
                    wire:model.live="form.reasonReference.{{ $index }}.type"
                >
                    @foreach (__('device-requests.reason_types') as $type => $label)
                        <option value="{{ $type }}">{{ $label }}</option>
                    @endforeach
                </select>
                <x-input-error for="form.reasonReference.{{ $index }}.type" />
            </div>
            <div class="form-group group">
                <label for="deviceReason{{ $index }}" class="label required">{{ __('device-requests.form.reason_record') }}</label>
                <select
                    id="deviceReason{{ $index }}"
                    class="input-select peer w-full"
                    wire:model="form.reasonReference.{{ $index }}.uuid"
                >
                    <option value="">{{ __('device-requests.form.choose_reason') }}</option>
                    @foreach ($this->reasons[$reason['type']] ?? [] as $uuid => $label)
                        <option value="{{ $uuid }}">{{ $label }}</option>
                    @endforeach
                </select>
                @if (empty($this->reasons[$reason['type']]))
                    <p class="mt-1 text-xs text-gray-500">{{ __('device-requests.form.no_reasons') }}</p>
                @endif
                <x-input-error for="form.reasonReference.{{ $index }}.uuid" />
            </div>
            <button type="button" class="button-minor" wire:click="removeReason({{ $index }})">
                {{ __('device-requests.form.remove') }}
            </button>
        </div>
    @endforeach
    <button type="button" class="button-minor" wire:click="addReason">{{ __('device-requests.form.add_reason') }}</button>
</fieldset>
