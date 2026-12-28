<x-layouts.patient
    :personId="$personId"
    :patientFullName="$patientFullName"
    :hideNavigation="true"
    :title="__('care-plan.new_care_plan')"
>
    <x-slot name="headerActions"></x-slot>

    <div class="shift-content mt-6 w-full max-w-7xl px-4">
        <p class="mb-4 text-gray-600 dark:text-gray-300">{{ __('care-plan.select_encounter') }}</p>

        @if ($this->encounters->isEmpty())
            <p class="text-sm text-amber-600">{{ __('care-plan.no_ehealth_encounters') }}</p>
        @else
            <x-tables.index
                :columns="[
                    ['label' => __('care-plan.encounter')],
                    ['label' => __('care-plan.encounter_date')],
                    ['label' => __('care-plan.episode')],
                    ['label' => __('forms.actions'), 'class' => 'text-center'],
                ]"
                :paginator="$this->encounters"
            >
                @foreach ($this->encounters as $encounter)
                    <tr wire:key="encounter-{{ $encounter['id'] }}">
                        <td class="font-medium text-gray-900 dark:text-white">№ {{ $encounter['id'] }}</td>
                        <td>{{ $encounter['startedAt'] }}</td>
                        <td>{{ $encounter['episodeName'] }}</td>
                        <td class="text-center">
                            <a
                                href="{{ route('persons.encounters.care-plans.create', [legalEntity(), $personId, $encounter['id']]) }}"
                                wire:navigate
                                class="button-primary-outline px-4 py-1.5 text-sm"
                            >
                                {{ __('forms.select') }}
                            </a>
                        </td>
                    </tr>
                @endforeach
            </x-tables.index>
        @endif
    </div>
</x-layouts.patient>
