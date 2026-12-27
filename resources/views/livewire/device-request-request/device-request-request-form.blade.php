@php
    $isReadonly ??= false;
    $isStored = isset($deviceRequestUuid);
@endphp

<x-layouts.patient
    :personId="$personId"
    :patientFullName="$patientFullName"
    :hideNavigation="true"
    :showLegacyMessages="false"
    :title="__('device-requests.form.title') . ' - ' . $patientFullName"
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
            @if ($summary ?? '')
                <p class="mb-6" role="status">{{ $summary }}</p>
            @endif
            @if ($isSubmissionPending ?? false)
                <div class="mb-6 flex flex-wrap items-center gap-4" role="status" wire:poll.10s="checkSubmission">
                    <p>{{ __('device-requests.submission_pending') }}</p>
                    <button
                        type="button"
                        class="button-minor"
                        @click="$dispatch('sync-device-request-request', { uuid: @js($form->uuid) })"
                    >
                        {{ __('device-requests.submission_check') }}
                    </button>
                </div>
            @endif

            @include('livewire.clinical-request.parts.context')

            <form wire:submit="prepareSignature" class="space-y-6">
                <fieldset @disabled($isReadonly) class="space-y-6">
                    @include('livewire.device-request-request.parts.device')
                    @include('livewire.device-request-request.parts.quantity')
                    @include('livewire.device-request-request.parts.parameters')
                    @include('livewire.device-request-request.parts.reasons')
                    @include('livewire.device-request-request.parts.notification')
                </fieldset>

                <div class="flex flex-wrap gap-4">
                    <a href="{{ $this->encounterUrl }}" class="button-minor">{{ __('forms.back') }}</a>
                    @if (!$isReadonly)
                        @if ($isStored)
                            <button
                                type="button"
                                class="button-minor"
                                wire:click="deleteDraft"
                                wire:confirm="{{ __('device-requests.delete_confirmation') }}"
                            >
                                {{ __('forms.delete') }}
                            </button>
                            @if ($form->programId !== '')
                                <button type="button" class="button-minor" wire:click="prequalify" wire:loading.attr="disabled">
                                    {{ __('device-requests.check_in_ehealth') }}
                                </button>
                            @endif
                        @endif
                        <button type="button" class="button-minor" wire:click="save" wire:loading.attr="disabled">
                            {{ __('forms.save') }}
                        </button>
                        <button type="submit" class="button-primary" wire:loading.attr="disabled">
                            {{ __('forms.create_and_sign') }}
                        </button>
                    @elseif (!$isSubmissionPending)
                        <a
                            href="{{ route('persons.device-requests.view', [legalEntity(), 'person' => $personId, 'deviceRequest' => $deviceRequestUuid]) }}"
                            class="button-primary"
                        >{{ __('device-requests.labels.details') }}</a>
                    @endif
                </div>
            </form>

            @if ($isStored)
                <livewire:device-request-request.device-request-request-submission
                    :person-id="$personId"
                    :key="'device-request-request-submission-' . $deviceRequestUuid"
                />
            @endif
        </div>
    </div>
</x-layouts.patient>
