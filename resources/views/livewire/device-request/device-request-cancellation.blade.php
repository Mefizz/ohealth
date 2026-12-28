<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    @if ($form->uuid !== '')
        <x-signature-modal method="sign">
            <x-slot:customFields>
                <x-referral-status-fields
                    reason-model="form.statusReason"
                    letter-model="form.explanation"
                    :reasons="$this->reasons"
                />
            </x-slot:customFields>
        </x-signature-modal>
    @endif
</div>
