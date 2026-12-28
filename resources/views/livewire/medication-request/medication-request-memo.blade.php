@assets
    <script src="{{ asset('js/print-sandboxed.js') }}"></script>
@endassets

<div @medication-request-memo-prepared.window="window.printSandboxedHtml($event.detail.html)" x-data>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
</div>
