<?php

declare(strict_types=1);

namespace App\Livewire\Auth;

use App\Classes\Cipher\CipherSignatureProvider;
use App\Core\BaseForm;
use App\Events\EhealthUserVerified;
use App\Exceptions\Cipher\CipherConnectionException;
use App\Exceptions\Cipher\CipherException;
use App\Livewire\Actions\Logout;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;

#[Layout('layouts.guest')]
class VerifyPersonality extends Component
{
    public BaseForm $form;

    public function login(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);
        $validated = $this->form->validate($this->form->signingRules());

        try {
            $response = new CipherSignatureProvider()->getPersonalData(
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
            );
        } catch (CipherException|CipherConnectionException $exception) {
            $exception->handle('Error when loading KEP key', 'Сталася помилка під час завантаження ключа');

            return;
        }

        $taxId = $response?->getTaxId();
        $fullName = Str::lower(Str::squish((string) $response?->getOwnerFullName()));

        /*
         * Search for the Party (person) based on the e-signature data.
         * We no longer check for `whereNull('user_id')` as this column
         * was removed from the 'parties' table during refactoring.
         */
        $party = blank($taxId) || $fullName === ''
            ? null
            : Party::whereTaxId($taxId)->matchingFullName($fullName)->first();

        $user = Auth::user();

        if (!$party || ($user->partyId && (int) $user->partyId !== $party->id)) {
            Session::flash('error', 'Співпадінь не знайдено, зверніться до адміністратора');

            return;
        }

        /*
         * This check (`!$user->partyId`) is crucial for idempotency.
         * It handles scenarios where a user might land on this verification
         * page even after they are already linked to a Party.
         *
         * How can this happen?
         * 1. User verifies successfully, `$user->partyId` is set.
         * 2. They are redirected to the dashboard.
         * 3. They use the browser's "Back" button, which re-loads this page.
         * 4. They (mistakenly) try to submit the form a second time.
         *
         * This `if` block prevents our code from trying to re-link an
         * already-linked user.
         */
        if (!$user->partyId) {
            $user->partyId = $party->id;
            $user->save();
        }

        $legalEntityUuid = Session::pull('selected_legal_entity_uuid');
        $legalEntity = LegalEntity::whereUuid($legalEntityUuid)->firstOrFail();

        $positions = $party->employees()->whereLegalEntityId($legalEntity->id)->availableForEmail($user->email);

        $linkedPositions = (clone $positions)->whereNull('user_id')->update(['user_id' => $user->id]);

        if ($linkedPositions === 0 && (clone $positions)->whereUserId($user->id)->doesntExist()) {
            Session::flash('error', __('auth.login.error.no_active_positions'));

            return;
        }

        EhealthUserVerified::dispatch($user, $legalEntity->id);

        $this->redirectRoute('dashboard', ['legalEntity' => $legalEntity], navigate: true);
    }

    /**
     * Cancel the login: end the session and return to the login page.
     *
     * @return RedirectResponse|Redirector|bool
     */
    public function cancel(): RedirectResponse|Redirector|bool
    {
        return app(Logout::class)();
    }
}
