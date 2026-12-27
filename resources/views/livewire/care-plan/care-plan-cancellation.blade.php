<div>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <x-signature-modal method="sign">
        <x-slot:customFields>
            @if ($showSignatureModal)
                @include('livewire.care-plan.parts.status-reason', [
                    'id' => 'care-plan-cancellation-reason',
                    'warning' => __('care-plan.cancel_care_plan_irreversible_warning'),
                ])
            @endif
        </x-slot:customFields>
    </x-signature-modal>
</div>
