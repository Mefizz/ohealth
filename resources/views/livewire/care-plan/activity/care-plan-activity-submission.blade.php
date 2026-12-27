<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <x-signature-modal method="sign" />
</div>
