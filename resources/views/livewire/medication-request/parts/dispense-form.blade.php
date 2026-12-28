@php
    $isFundedByNhs = $form->fundingSource === \App\Enums\MedicalProgram\FundingSource::NHS->value;
@endphp

<div class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
    <h3 class="mb-4 text-lg font-semibold text-gray-900 dark:text-white">
        {{ __('medication-requests.pharmacy.dispense_title') }}
    </h3>

    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
        <div class="md:col-span-2">
            <label for="dispense-medication" class="mb-1 block text-sm font-medium">
                {{ __('medication-requests.pharmacy.medication') }} *
            </label>
            <select id="dispense-medication" class="input-select peer w-full" wire:model="form.participantId">
                <option value="">{{ __('medication-requests.pharmacy.medication_placeholder') }}</option>
                @foreach ($form->participants as $participant)
                    <option value="{{ $participant['id'] }}">{{ $participant['medication_name'] }}</option>
                @endforeach
            </select>
            @error('form.participantId')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="dispense-code" class="mb-1 block text-sm font-medium">
                {{ __('medication-requests.pharmacy.code') }} *
            </label>
            <input
                type="text"
                id="dispense-code"
                class="input peer w-full"
                wire:model="form.code"
                autocomplete="off"
            />
            @error('form.code')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="dispense-quantity" class="mb-1 block text-sm font-medium">
                {{ __('medication-requests.pharmacy.quantity') }} *
            </label>
            <input
                type="number"
                id="dispense-quantity"
                class="input peer w-full"
                wire:model="form.medicationQty"
                min="0"
                step="any"
                autocomplete="off"
            />
            @error('form.medicationQty')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="dispense-sell_price" class="mb-1 block text-sm font-medium">
                {{ __('medication-requests.pharmacy.sell_price') }} @if ($isFundedByNhs) * @endif
            </label>
            <input
                type="number"
                id="dispense-sell_price"
                class="input peer w-full"
                wire:model="form.sellPrice"
                min="0"
                step="any"
                autocomplete="off"
            />
            @error('form.sellPrice')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="dispense-discount_amount" class="mb-1 block text-sm font-medium">
                {{ __('medication-requests.pharmacy.discount_amount') }} @if ($isFundedByNhs) * @endif
            </label>
            <input
                type="number"
                id="dispense-discount_amount"
                class="input peer w-full"
                wire:model="form.discountAmount"
                min="0"
                step="any"
                autocomplete="off"
            />
            @error('form.discountAmount')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="dispense-payment_amount" class="mb-1 block text-sm font-medium">
                {{ __('medication-requests.pharmacy.payment_amount') }} *
            </label>
            <input
                type="number"
                id="dispense-payment_amount"
                class="input peer w-full"
                wire:model="form.paymentAmount"
                min="0"
                step="any"
                autocomplete="off"
            />
            @error('form.paymentAmount')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="dispense-payment_id" class="mb-1 block text-sm font-medium">
                {{ __('medication-requests.pharmacy.payment_id') }}
            </label>
            <input
                type="text"
                id="dispense-payment_id"
                class="input peer w-full"
                wire:model="form.paymentId"
                autocomplete="off"
            />
            @error('form.paymentId')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="mt-6 flex justify-end">
        <button type="button" class="button-primary" wire:click="openDispenseSignature">
            {{ __('medication-requests.pharmacy.dispense') }}
        </button>
    </div>
</div>
