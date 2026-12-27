@use(App\Enums\ResourceType)

{{-- Medical records of the patient the activity is planned because of --}}
@php
    $reasonTypes = [
        ResourceType::CONDITION->value => __('care-plan.reason_reference_types.condition'),
        ResourceType::DIAGNOSTIC_REPORT->value => __('care-plan.reason_reference_types.diagnostic_report'),
        ResourceType::OBSERVATION->value => __('care-plan.reason_reference_types.observation'),
    ];
@endphp

<fieldset class="fieldset">
    <legend class="legend">{{ __('care-plan.grounds_for_prescription') }}</legend>

    <div class="form-group group mb-6">
        <label for="{{ $prefix }}-reason" class="label">{{ __('care-plan.activity_fields.medical_record') }}</label>
        <select
            id="{{ $prefix }}-reason"
            class="input-select peer w-full"
            @change="
                if ($event.target.value) {
                    $wire.addReason(...$event.target.value.split('|'));
                    $event.target.value = '';
                }
            "
        >
            <option value="">{{ __('forms.select') }}</option>
            @foreach ($this->reasons as $type => $records)
                @if ($records !== [])
                    <optgroup label="{{ $reasonTypes[$type] }}">
                        @foreach ($records as $uuid => $record)
                            <option value="{{ $type }}|{{ $uuid }}" wire:key="{{ $prefix }}-reason-{{ $uuid }}">
                                {{ $record['name'] }} ({{ $record['date'] }})
                            </option>
                        @endforeach
                    </optgroup>
                @endif
            @endforeach
        </select>
        <x-input-error for="form.reasonReference" />
    </div>

    <h4 class="mb-4 text-base font-semibold text-gray-900 dark:text-white">
        {{ __('care-plan.justification_of_grounds') }}
    </h4>

    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="thead-input">
                <tr>
                    <th scope="col" class="px-4 py-3 font-medium">{{ __('care-plan.date') }}</th>
                    <th scope="col" class="px-4 py-3 font-medium">{{ __('care-plan.name') }}</th>
                    <th scope="col" class="px-4 py-3 text-right font-medium">{{ __('care-plan.action') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @forelse ($form->reasonReference as $reason)
                    @php($record = $this->reasons[$reason['type']][$reason['uuid']] ?? null)
                    <tr wire:key="{{ $prefix }}-chosen-{{ $reason['uuid'] }}" class="hover:bg-gray-50 dark:hover:bg-gray-700/50">
                        <td class="px-4 py-3 whitespace-nowrap text-gray-500 dark:text-gray-400">{{ $record['date'] ?? '-' }}</td>
                        <td class="px-4 py-3 text-gray-900 dark:text-white">
                            <span class="mr-2 inline-flex items-center rounded bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-800 dark:bg-blue-900 dark:text-blue-200">
                                {{ $reasonTypes[$reason['type']] ?? $reason['type'] }}
                            </span>
                            {{ $record['name'] ?? __('care-plan.ground_name_unavailable') }}
                        </td>
                        <td class="px-4 py-3 text-right">
                            <button
                                type="button"
                                wire:click="removeReason('{{ $reason['uuid'] }}')"
                                aria-label="{{ __('forms.delete') }}"
                                class="text-red-500 transition-colors hover:text-red-700"
                            >
                                @icon('delete', 'w-5 h-5')
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3" class="px-4 py-8 text-center text-gray-400 italic">
                            {{ __('care-plan.activity_fields.no_grounds') }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</fieldset>
