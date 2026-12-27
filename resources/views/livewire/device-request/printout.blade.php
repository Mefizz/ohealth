<!DOCTYPE html>
<html lang="uk">
<head>
    <meta charset="utf-8" />
    <title>{{ __('device-requests.labels.memo') }} {{ $record['requisition'] }}</title>
    <style>
        @page {
            size: A5;
            margin: 10mm;
        }
        body {
            font: 11px sans-serif;
            max-width: 128mm;
            margin: auto;
        }
        h1 {
            font-size: 17px;
        }
        dt {
            font-weight: bold;
        }
        dd {
            margin: 0 0 5px;
        }
        img {
            max-width: 100%;
        }
        .grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px;
        }
    </style>
</head>
<body>
    <h1>{{ __('device-requests.labels.memo_title') }}</h1>
    <p>{{ __('device-requests.labels.patient') }}: {{ $person->fullName }}</p>
    <p>{{ __('device-requests.labels.request_number') }}: <strong>{{ $record['requisition'] }}</strong></p>
    <img alt="{{ __('device-requests.labels.barcode') }}" src="data:image/png;base64,{{ $barcode }}" />
    @include('livewire.device-request.record-details', ['record' => $record])
    @if (!empty($record['program']))
        <p>{{ __('device-requests.labels.program_short') }}: {{ data_get($record, 'program.display_value') }}</p>
        <p>
            {{ __('device-requests.labels.funding') }}: {{ $program['funding_source'] ?? '' }}
        </p>
    @endif
    @if (filled($verificationCode))
        <p>{{ __('device-requests.labels.verification_code') }}: <strong>{{ $verificationCode }}</strong></p>
    @endif
</body>
</html>
