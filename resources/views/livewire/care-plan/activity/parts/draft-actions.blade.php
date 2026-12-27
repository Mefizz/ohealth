<div class="mt-6 flex justify-start gap-3">
    <button type="button" class="button-minor" @click="$wire.showDrawer = false">{{ __('forms.cancel') }}</button>

    <button type="submit" class="button-primary-outline" wire:loading.attr="disabled" wire:target="save, prepareSignature">
        {{ __('forms.save') }}
    </button>

    <button
        type="button"
        class="button-primary"
        wire:click="prepareSignature"
        wire:loading.attr="disabled"
        wire:target="save, prepareSignature"
    >
        {{ __('forms.save_and_sign') }}
    </button>
</div>
