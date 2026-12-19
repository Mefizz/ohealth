<?php

declare(strict_types=1);

namespace Tests\Feature\Encounter;

use App\Contracts\SignatureProvider;
use App\Livewire\EncounterPackage\EncounterPackageEdit;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\Person\Person;
use App\Models\Preperson;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EncounterSignatureStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->mock(SignatureProvider::class)->shouldReceive('getCertificateAuthorities')->andReturn([]);
    }

    public function test_prescription_signature_renders_only_the_creation_handler(): void
    {
        Livewire::test(EncounterSignatureStateHarness::class)
            ->set('actionType', 'sign_eprescription')
            ->set('showSignatureModal', true)
            ->assertSeeHtml('wire:submit="sign"')
            ->assertDontSeeHtml('wire:submit="cancelSelectedEncounter"')
            ->call('sign')
            ->assertSet('signedAction', 'sign_eprescription');
    }

    public function test_cancellation_signature_renders_only_the_cancellation_handler(): void
    {
        Livewire::test(EncounterSignatureStateHarness::class)
            ->set('actionType', 'cancel_encounter')
            ->set('showSignatureModal', true)
            ->assertSeeHtml('wire:submit="cancelSelectedEncounter"')
            ->assertDontSeeHtml('wire:submit="sign"');
    }

    #[DataProvider('unrelatedSignatureActions')]
    public function test_misrouted_cancellation_does_not_validate_an_unrelated_signature(?string $action): void
    {
        Livewire::test(EncounterSignatureStateHarness::class)
            ->set('actionType', $action)
            ->set('showSignatureModal', true)
            ->call('cancelSelectedEncounter')
            ->assertHasNoErrors()
            ->assertSet('actionType', $action)
            ->assertSet('showSignatureModal', true);
    }

    public static function unrelatedSignatureActions(): array
    {
        return ['prescription' => ['sign_eprescription'], 'encounter' => [null]];
    }

    public function test_cancellation_requires_its_reason_and_explanation(): void
    {
        Livewire::test(EncounterSignatureStateHarness::class)
            ->set('actionType', 'cancel_encounter')
            ->call('cancelSelectedEncounter')
            ->assertHasErrors([
                'cancellationForm.cancellationReason',
                'cancellationForm.explanatoryLetter',
            ]);
    }
}

class EncounterSignatureStateHarness extends EncounterPackageEdit
{
    public string $signedAction = '';

    public function boot(): void
    {
    }

    public function mount(?LegalEntity $legalEntity = null, ?Encounter $encounter = null, ?Person $person = null, ?Preperson $preperson = null): void
    {
        $this->isReadonly = true;
        $this->form->encounter['periodDate'] = '22.10.2026';
        $this->dictionaries['eHealth/encounter_classes'] = [];
    }

    public function signEncounterEPrescription(): void
    {
        $this->signedAction = 'sign_eprescription';
    }

    public function render(): View
    {
        return view()->file(__DIR__.'/Fixtures/encounter-signature.blade.php');
    }
}
