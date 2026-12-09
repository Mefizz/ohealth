<?php

declare(strict_types=1);

namespace App\Traits;

use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationDetails;
use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\Party\Verification as VerificationData;
use App\Enums\Party\VerificationStatus;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Notifications\PartyVerificationStatusChanged;
use App\Repositories\Repository;
use Illuminate\Support\Collection;

trait ProcessesPartyVerificationResponses
{
    /**
     * Stores a page of party verifications from GET /api/parties/verifications (party_verification:read).
     *
     * @param  EHealthResponse  $response  The API response object.
     * @param  LegalEntity  $legalEntity  The legal entity context.
     * @return void
     */
    private function processPartyVerificationResponse(EHealthResponse $response, LegalEntity $legalEntity): void
    {
        /** @var PartyVerificationGetMany $verifications */
        $verifications = $response->validate();

        $this->storePartyVerifications(
            $verifications->toBase()->map(
                static fn (PartyVerificationDetails $details): VerificationData => objectMapper()->map($details, VerificationData::class)
            ),
            $legalEntity
        );
    }

    /**
     * Stores the verification of one party from GET or PATCH /api/parties/{id}/verification.
     *
     * @param  string  $partyUuid  The UUID of the party.
     * @param  EHealthResponse  $response  The API response object.
     * @param  LegalEntity  $legalEntity  The legal entity context.
     * @return void
     */
    private function processPartyVerificationDetail(
        string $partyUuid,
        EHealthResponse $response,
        LegalEntity $legalEntity
    ): void {
        /** @var PartyVerificationDetails $details */
        $details = $response->validate();

        $data = objectMapper()->map($details, VerificationData::class);
        $data->partyUuid = $partyUuid;

        $this->storePartyVerifications(collect([$data]), $legalEntity);
    }

    /**
     * Stores party verifications and notifies the users of a party that is no longer verified.
     *
     * @param  Collection<int, VerificationData>  $verifications
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    private function storePartyVerifications(Collection $verifications, LegalEntity $legalEntity): void
    {
        if ($verifications->isEmpty()) {
            return;
        }

        $parties = Party::whereIn('uuid', $verifications->pluck('partyUuid'))
            ->with('users')
            ->get()
            ->keyBy('uuid');

        if ($parties->isEmpty()) {
            return;
        }

        Repository::party()->syncVerifications($verifications);

        foreach ($verifications->keyBy('partyUuid') as $partyUuid => $data) {
            $party = $parties->get($partyUuid);

            if ($party?->verification_status !== VerificationStatus::VERIFIED->value
                || $data->verificationStatus === VerificationStatus::VERIFIED->value
            ) {
                continue;
            }

            foreach ($party->users as $userToNotify) {
                $userToNotify->notify(new PartyVerificationStatusChanged($party, $data->verificationStatus, $legalEntity));
            }
        }
    }
}
