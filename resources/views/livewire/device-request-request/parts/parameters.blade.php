@if ($this->parameterDefinitions !== [])
    <fieldset class="fieldset-card p-4 sm:p-6">
        <legend class="legend">{{ __('device-requests.form.parameters') }}</legend>
        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
            @foreach ($this->parameterDefinitions as $key => $parameter)
                @php
                    $field = 'form.parameterValues.' . $key;
                    $inputId = 'deviceParameter' . $loop->index;
                @endphp

                <div class="form-group group" wire:key="parameter-{{ $key }}">
                    <label for="{{ $inputId }}" @class(['label', 'required' => $parameter['isRequired']])>{{ $parameter['label'] }}</label>
                    @switch($parameter['type'])
                        @case('boolean')
                            <select id="{{ $inputId }}" class="input-select peer w-full" wire:model="{{ $field }}">
                                <option value="">{{ __('device-requests.form.unset') }}</option>
                                <option value="1">{{ __('device-requests.form.yes') }}</option>
                                <option value="0">{{ __('device-requests.form.no') }}</option>
                            </select>
                            @break
                        @case('codeable_concept')
                            <select id="{{ $inputId }}" class="input-select peer w-full" wire:model="{{ $field }}">
                                <option value="">{{ __('device-requests.form.choose_value') }}</option>
                                @foreach ($parameter['options'] as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @break
                        @case('quantity')
                            @include('livewire.device-request-request.parts.measurement', ['label' => __('device-requests.form.value')])
                            @break
                        @case('range')
                            @include('livewire.device-request-request.parts.measurement', [
                                'field' => $field . '.low',
                                'label' => __('device-requests.form.minimum'),
                            ])
                            @include('livewire.device-request-request.parts.measurement', [
                                'field' => $field . '.high',
                                'inputId' => $inputId . 'High',
                                'label' => __('device-requests.form.maximum'),
                            ])
                            @break
                        @default
                            @if ($parameter['allowed'] === null)
                                <input type="text" id="{{ $inputId }}" class="input peer w-full" wire:model="{{ $field }}" />
                            @else
                                <select id="{{ $inputId }}" class="input-select peer w-full" wire:model="{{ $field }}">
                                    <option value="">{{ __('device-requests.form.choose_value') }}</option>
                                    @foreach ($parameter['allowed'] as $value)
                                        <option value="{{ $value }}">{{ $value }}</option>
                                    @endforeach
                                </select>
                            @endif
                    @endswitch
                    <x-input-error for="{{ $field }}" />
                </div>
            @endforeach
        </div>
    </fieldset>
@endif
