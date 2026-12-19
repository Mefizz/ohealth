<div @if ($pendingCompletions !== []) wire:poll.5s="checkPendingCompletions" @endif>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />

    @if ($this->serviceRequest !== null)
        @include('livewire.encounter-package.parts.incoming-referral-card', ['incomingReferral' => $this->serviceRequest])
    @endif

    {{-- The section of the encounter page can be collapsed, which would hide the modals inside it --}}
    @teleport('body')
        <div>
            @include('livewire.service-request.parts.completion-modal')
            @include('livewire.service-request.parts.completion-job-modal', ['incomingReferral' => $this->serviceRequest])
        </div>
    @endteleport
</div>
