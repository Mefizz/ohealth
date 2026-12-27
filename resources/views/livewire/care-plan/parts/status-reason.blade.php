<div class="space-y-4">
    <p class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-600 dark:bg-amber-950/40 dark:text-amber-100">
        {{ $warning }}
    </p>
    <div>
        <label for="{{ $id }}" class="default-label">{{ __('care-plan.status_reason') }} *</label>
        <select id="{{ $id }}" class="input-modal" wire:model="form.statusReason">
            <option value="">{{ __('forms.select') }}</option>
            @foreach ($this->reasons as $code => $description)
                <option value="{{ $code }}" wire:key="{{ $id }}-{{ $code }}">{{ $description }}</option>
            @endforeach
        </select>
        @error('form.statusReason')
            <p class="text-error">{{ $message }}</p>
        @enderror
    </div>
</div>
