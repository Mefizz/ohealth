<?php

declare(strict_types=1);

return [
    'search_local' => 'Search patient card',
    'search_in_ehealth' => 'Search eHealth',
    'search_failed' => 'Failed to search in eHealth. Try again.',
    'signed_details_pending' => 'ESOZ accepted the signature. Full details are pending. Use Synchronize signed prescriptions in the patient registry; do not sign again.',
    'signed_details_synchronized' => 'Signed prescription details synchronized.',
    'synchronize_signed_details' => 'Synchronize signed prescriptions',

    'signing_details_wrong_request' => 'eHealth returned a different request. Signing was stopped. Refresh the request details and try again.',
    'signing_details_wrong_patient' => 'The patient in the eHealth response does not match this request. Signing was stopped.',
    'signing_details_not_new' => 'The eHealth request is no longer NEW. Check its status before trying to sign again.',
    'signing_details_incomplete' => 'eHealth returned incomplete request details. Refresh and try again; a list summary cannot be signed.',
    'signing_details_invalid_seed' => 'eHealth returned an invalid signing seed. Refresh the request details and try again.',
    'resume_signing' => 'Continue signing',
    'pending_signing_note' => 'The request already exists. Continuing signs that request without creating a duplicate; editing the form does not change the existing request.',

    'pharmacy' => [
        'title' => 'Electronic prescriptions',
        'search_label' => 'Search by electronic prescription number',
        'search_button' => 'Find prescription',
        'search_hint' => 'Enter the 16-character prescription number from the SMS or the patient leaflet. Only a pharmacy can dispense it.',
        'search_empty' => 'No prescriptions with this number are found.',
        'program' => 'Program: :name',
        'select' => 'Select to dispense',
        'dispense_title' => 'Dispense of the prescription',
        'dispense' => 'Dispense',
        'request' => 'electronic prescription',
        'request_number' => 'electronic prescription number',
        'medication' => 'Medication',
        'medication_placeholder' => 'Select a medication',
        'code' => 'Confirmation code from the SMS',
        'quantity' => 'Quantity to dispense',
        'sell_price' => 'Price per unit, UAH',
        'discount_amount' => 'Discount amount, UAH',
        'payment_amount' => 'Paid by the patient, UAH',
        'payment_id' => 'Receipt number',
        'messages' => [
            'unavailable' => 'The electronic prescription cannot be dispensed. Repeat the search.',
            'pharmacist_missing' => 'No pharmacist with a division is found to dispense the prescription.',
            'program_unavailable' => 'Failed to get the medications of the program for this prescription.',
            'dispensed' => 'The electronic prescription is dispensed.',
            'not_processed' => 'eHealth has not completed the dispense. Check the prescription status.',
            'dispense_failed' => 'Failed to dispense the prescription. Try again.',
        ],
    ],
];
