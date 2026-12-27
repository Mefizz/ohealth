<?php

declare(strict_types=1);

namespace App\Dto\MedicationRequestRequest;

use App\Dto\DosageInstruction\Ehealth as DosageInstructionEhealth;
use App\Dto\EhealthMapping;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Livewire\MedicationRequestRequest\Forms\MedicationRequestDraftForm;
use Carbon\CarbonImmutable;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Request to issue a prescription in the format expected by the eHealth API.
 * Properties without #[Map] are taken from the form property with the same name.
 */
#[Map(source: MedicationRequestDraftForm::class)]
class Ehealth
{
    use EhealthMapping;

    #[Map(source: 'patientUuid')]
    public string $personId;

    #[Map(source: 'requesterEmployeeUuid')]
    public string $employeeId;

    #[Map(source: 'divisionUuid')]
    public string $divisionId;

    #[Map(source: 'informWith', transform: [self::class, 'informWith'])]
    public ?string $informWith = null;

    #[Map(source: 'startedAt', transform: [self::class, 'today'])]
    public string $createdAt;

    #[Map(source: 'startedAt', transform: [self::class, 'date'])]
    public string $startedAt;

    #[Map(source: 'startedAt', transform: [self::class, 'endedAt'])]
    public string $endedAt;

    public string $medicationId;

    #[Map(source: 'quantity', transform: [self::class, 'number'])]
    public float $medicationQty;

    #[Map(source: 'programId', transform: [self::class, 'medicalProgram'])]
    public string $medicalProgramId;

    public string $intent;

    public string $category;

    /** @var list<ReferenceEhealth> */
    #[Map(source: 'basedOn', transform: [ReferenceEhealth::class, 'resources'])]
    public array $basedOn = [];

    #[Map(source: 'encounterUuid', transform: [ReferenceEhealth::class, 'encounter'])]
    public ReferenceEhealth $context;

    /** @var list<array<string, mixed>> */
    #[Map(source: 'signature', transform: [self::class, 'dosageInstruction'])]
    public array $dosageInstruction;

    /** @var array{system: string, code: string, value: float}|null */
    #[Map(source: 'containerVolume', transform: [self::class, 'containerDosage'])]
    public ?array $containerDosage = null;

    public string $note;

    /**
     * Authentication method the patient is informed with, null when it is not chosen or the medical program does not
     * inform patients.
     *
     * @param  string  $authMethodId
     * @param  MedicationRequestDraftForm  $form
     * @return string|null
     */
    public static function informWith(string $authMethodId, MedicationRequestDraftForm $form): ?string
    {
        return $authMethodId === '' || $form->isNotificationDisabled() ? null : $authMethodId;
    }

    /**
     * Date the request is created.
     *
     * @return string
     */
    public static function today(): string
    {
        return CarbonImmutable::today(config('app.timezone'))->toDateString();
    }

    /**
     * Date from the form in the format of eHealth.
     *
     * @param  string  $date
     * @return string
     */
    public static function date(string $date): string
    {
        return CarbonImmutable::createFromFormat(config('app.date_format'), $date)->toDateString();
    }

    /**
     * Last day of the course.
     *
     * @param  string  $startedAt
     * @param  MedicationRequestDraftForm  $form
     * @return string
     */
    public static function endedAt(string $startedAt, MedicationRequestDraftForm $form): string
    {
        return $form->courseEnd()->toDateString();
    }

    /**
     * Number the user entered.
     *
     * @param  int|float|string  $value
     * @return float
     */
    public static function number(int|float|string $value): float
    {
        return (float) $value;
    }

    /**
     * UUID of the medical program, the default one when none is chosen.
     *
     * @param  string  $programId
     * @param  MedicationRequestDraftForm  $form
     * @return string
     */
    public static function medicalProgram(string $programId, MedicationRequestDraftForm $form): string
    {
        return $form->effectiveProgramId();
    }

    /**
     * The only dosage instruction of the prescription.
     *
     * @param  string  $signature
     * @param  MedicationRequestDraftForm  $form
     * @return list<array<string, mixed>>
     */
    public static function dosageInstruction(string $signature, MedicationRequestDraftForm $form): array
    {
        return [DosageInstructionEhealth::fromForm($signature, $form)];
    }

    /**
     * Volume of the primary package, null when it is not chosen.
     *
     * @param  string  $volume
     * @param  MedicationRequestDraftForm  $form
     * @return array{system: string, code: string, value: float}|null
     */
    public static function containerDosage(string $volume, MedicationRequestDraftForm $form): ?array
    {
        return $volume === '' ? null : [
            'system' => DosageInstructionEhealth::UNIT_SYSTEM,
            'code' => $form->containerUnit,
            'value' => (float) $volume,
        ];
    }
}
