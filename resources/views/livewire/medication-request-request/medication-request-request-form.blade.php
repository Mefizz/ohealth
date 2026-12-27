@php
    $isReadonly ??= false;
    $isStored = isset($medicationRequestId);
@endphp

<x-layouts.patient
    :personId="$personId"
    :patientFullName="$patientFullName"
    :hideNavigation="true"
    :showLegacyMessages="false"
    :title="__('medication-requests.form_title') . ' - ' . $patientFullName"
>
    <x-slot name="titleMarker">
        <x-ehealth-marker scope="mixed" />
    </x-slot>
    <x-slot name="headerActions">
        <a href="{{ $this->encounterUrl }}" class="button-minor">{{ __('forms.back') }}</a>
    </x-slot>

    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    <div class="breadcrumb-form shift-content p-4" @if ($isStored || filled($plannedActivityId ?? '')) wire:init="loadPage" @endif>
        <div class="mt-6 w-full max-w-screen-xl">
            @if ($encounterId !== null)
                <p class="mb-6 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('encounters.eprescription.encounter_number', ['number' => $encounterId]) }}
                </p>
            @endif
            @if ($isReadonly)
                <p class="mb-6" role="status">{{ $summary }}</p>
            @endif

            @include('livewire.clinical-request.parts.context')

            <form wire:submit="prepareSignature" class="space-y-6">
                <fieldset @disabled($isReadonly) class="space-y-6">
                    @include('livewire.medication-request-request.parts.medication')
                    @include('livewire.medication-request-request.parts.dosage')
                    @include('livewire.medication-request-request.parts.notification')
                </fieldset>

                <div class="flex flex-wrap gap-4">
                    <a href="{{ $this->encounterUrl }}" class="button-minor">{{ __('forms.back') }}</a>
                    @if (!$isReadonly)
                        @if ($isStored)
                            <button
                                type="button"
                                class="button-minor"
                                wire:click="deleteDraft"
                                wire:confirm="{{ __('medication-requests.delete_confirmation') }}"
                            >
                                {{ __('forms.delete') }}
                            </button>
                            <button type="button" class="button-minor" wire:click="prequalify" wire:loading.attr="disabled">
                                {{ __('medication-requests.check_in_ehealth') }}
                            </button>
                        @endif
                        <button type="button" class="button-minor" wire:click="save" wire:loading.attr="disabled">
                            {{ __('forms.save') }}
                        </button>
                        <button type="submit" class="button-primary" wire:loading.attr="disabled">
                            {{ __('forms.create_and_sign') }}
                        </button>
                    @elseif ($isAwaitingSignature)
                        <button
                            type="button"
                            class="button-minor"
                            @click="$dispatch('withdraw-medication-request-request', { uuid: @js($form->uuid) })"
                        >
                            {{ __('medication-requests.vidminiti_zaiavku') }}
                        </button>
                        <button
                            type="button"
                            class="button-minor"
                            @click="$dispatch('reopen-medication-request-request', { uuid: @js($form->uuid) })"
                        >
                            {{ __('medication-requests.change_request') }}
                        </button>
                        <button type="submit" class="button-primary" wire:loading.attr="disabled">
                            {{ __('medication-requests.resume_signing') }}
                        </button>
                    @elseif ($isIssued)
                        <button
                            type="button"
                            class="button-primary"
                            @click="$dispatch('print-medication-request', { uuid: @js($form->uuid) })"
                        >
                            {{ __('medication-requests.printout') }}
                        </button>
                    @endif
                </div>
            </form>

            @if ($isStored)
                <livewire:medication-request-request.medication-request-request-submission
                    :person-id="$personId"
                    :auth-methods="$authMethods"
                    :key="'medication-request-request-submission-' . $medicationRequestId"
                />
                <livewire:medication-request.medication-request-memo
                    :person-id="$personId"
                    :key="'medication-request-memo-' . $medicationRequestId"
                />
            @endif
        </div>
    </div>
</x-layouts.patient>
