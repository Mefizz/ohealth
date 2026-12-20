<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    @if ($form->uuid !== '')
        <x-signature-modal method="sign" />
    @endif
</div>
