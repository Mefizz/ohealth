{{-- Period of the activity; $prefix keeps the IDs of the drawers on one page unique, $isLive sends the dates once they are entered --}}
@foreach (['startedAt' => __('care-plan.start_date'), 'endedAt' => __('care-plan.end_date')] as $field => $label)
    <div class="form-group group" wire:key="{{ $prefix }}-{{ $field }}">
        <div class="datepicker-wrapper">
            <input
                type="text"
                id="{{ $prefix }}-{{ $field }}"
                wire:model{{ ($isLive ?? false) ? '.live' : '' }}="form.{{ $field }}"
                class="datepicker-input with-leading-icon input peer @error('form.' . $field) input-error @enderror"
                placeholder=" "
                autocomplete="off"
                datepicker-autohide
                datepicker-format="{{ frontendDateFormat() }}"
            />
            <label for="{{ $prefix }}-{{ $field }}" class="wrapped-label @if ($form->programId !== '') required @endif">
                {{ $label }}
            </label>
        </div>
        <x-input-error for="form.{{ $field }}" />
    </div>
@endforeach
