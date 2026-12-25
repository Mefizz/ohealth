<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    @if ($form->cancellingId !== '')
        <x-signature-modal method="sign">
            <x-slot:customFields>
                <x-referral-status-fields
                    reason-model="form.statusReason"
                    letter-model="form.explanatoryLetter"
                    :reasons="$this->statusReasons"
                />
            </x-slot:customFields>
        </x-signature-modal>
    @endif
</div>
