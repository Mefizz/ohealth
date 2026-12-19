<div @if ($pendingCompletions !== []) wire:poll.5s="checkPendingCompletions" @endif>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    @include('livewire.service-request.parts.completion-modal')
</div>
