<x-layouts.patient :showLegacyMessages="false"
    :personId="$personId"
    :uuid="$uuid"
    :patientFullName="$patientFullName"
    :title="__('care-plan.new_care_plan')"
    :hideNavigation="true"
    :breadcrumbs="[
        ['label' => __('general.home'), 'url' => route('dashboard', [legalEntity()])],
        ['label' => $patientFullName]
    ]"
>
    <x-slot name="titleMarker">
        <x-ehealth-marker scope="mixed" />
    </x-slot>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <x-slot name="headerActions"></x-slot>

    <div class="shift-content mt-6 pl-4">
        <div class="w-full max-w-screen-xl">
            @include('livewire.care-plan.parts.form')

            <div class="mt-8 flex items-center gap-4 pt-4">
                <a
                    href="{{ route('persons.encounters.package.show', [legalEntity(), $personId, $encounterId]) }}"
                    wire:navigate
                    class="button-primary-outline-red px-6 py-2.5"
                >
                    {{ __('forms.cancel') }}
                </a>

                <button
                    type="button"
                    class="button-primary-outline flex items-center gap-2 px-6 py-2.5"
                    wire:click="save"
                >
                    @icon('archive', 'w-4 h-4')
                    <span>{{ __('forms.save') }}</span>
                </button>

                <button type="button" x-on:click="$wire.showSignatureModal = true" class="button-primary px-8 py-2.5">
                    {{ __('care-plan.create_care_plan') }}
                </button>
            </div>
        </div>
    </div>

    <x-signature-modal method="sign" />
</x-layouts.patient>
