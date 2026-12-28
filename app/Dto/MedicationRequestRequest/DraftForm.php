<?php

declare(strict_types=1);

namespace App\Dto\MedicationRequestRequest;

use App\Dto\ServiceRequest\DraftForm as ServiceRequestDraftFormData;
use App\Livewire\MedicationRequestRequest\Forms\MedicationRequestDraftForm;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\DosageInstruction;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Services\Dictionary\MedicationProgramPicker;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;

/**
 * Stored request to issue a prescription mapped to form values.
 * Read by index, since a property path would call the relation methods of the model.
 * Properties are named after the form fields, so the form is filled with the DTO itself.
 */
#[Map(source: MedicationRequestRequest::class)]
class DraftForm
{
    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(source: '[references]', transform: [self::class, 'patientUuid'])]
    public string $patientUuid = '';

    #[Map(source: '[references]', transform: [self::class, 'encounterUuid'])]
    public string $encounterUuid = '';

    #[Map(source: '[references]', transform: [self::class, 'requesterUuid'])]
    public string $requesterEmployeeUuid = '';

    #[Map(source: '[references]', transform: [self::class, 'legalEntityUuid'])]
    public string $requesterLegalEntityUuid = '';

    #[Map(source: '[references]', transform: [self::class, 'divisionUuid'])]
    public string $divisionUuid = '';

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[references]', transform: [self::class, 'basedOn'])]
    public array $basedOn = [];

    #[Map(source: '[medicationId]')]
    public string $medicationId;

    #[Map(source: '[references]', transform: [self::class, 'medicationName'])]
    public string $medicationName = '';

    #[Map(source: '[medicationQty]', transform: [self::class, 'number'])]
    public float $quantity;

    #[Map(source: '[dosageInstructions]', transform: [self::class, 'unit'])]
    public string $quantityCode = '';

    #[Map(source: '[containerQuantity?][value]', if: new IsNotNull(), transform: [self::class, 'volume'])]
    public string $containerVolume = '';

    #[Map(source: '[containerQuantity?][code]', if: new IsNotNull())]
    public string $containerUnit = '';

    #[Map(source: '[medicationProgramId]', transform: [self::class, 'programId'])]
    public string $programId = '';

    #[Map(source: '[startedAt]', transform: [ServiceRequestDraftFormData::class, 'date'])]
    public string $startedAt = '';

    #[Map(source: '[endedAt]', transform: [ServiceRequestDraftFormData::class, 'date'])]
    public string $endedAt = '';

    #[Map(source: '[startedAt]', transform: [self::class, 'durationDays'])]
    public int $durationDays = 1;

    #[Map(source: '[dosageInstructions]', transform: [self::class, 'signature'])]
    public string $signature = '';

    #[Map(source: '[dosageInstructions]', transform: [self::class, 'patientInstruction'])]
    public string $patientInstruction = '';

    #[Map(source: '[dosageInstructions]', transform: [self::class, 'singleDose'])]
    public ?float $maxDosePerAdministration = null;

    #[Map(source: '[dosageInstructions]', transform: [self::class, 'dailyDose'])]
    public ?float $maxDosePerPeriod = null;

    #[Map(source: '[dosageInstructions]', transform: [self::class, 'isDoseExcessConfirmed'])]
    public bool $isDoseExcessConfirmed = false;

    #[Map(source: '[note]', if: new IsNotNull())]
    public string $note = '';

    #[Map(source: '[informWith]', if: new IsNotNull())]
    public string $informWith = '';

    /**
     * UUID of the patient.
     *
     * @param  Collection<int, Identifier>  $references
     * @return string
     */
    public static function patientUuid(Collection $references): string
    {
        return (string) self::reference($references, 'subject')?->value;
    }

    /**
     * UUID of the encounter the request is issued in.
     *
     * @param  Collection<int, Identifier>  $references
     * @return string
     */
    public static function encounterUuid(Collection $references): string
    {
        return (string) self::reference($references, 'context')?->value;
    }

    /**
     * UUID of the employee who issues the request.
     *
     * @param  Collection<int, Identifier>  $references
     * @return string
     */
    public static function requesterUuid(Collection $references): string
    {
        return (string) self::reference($references, 'requester')?->value;
    }

    /**
     * UUID of the legal entity the requester works in.
     *
     * @param  Collection<int, Identifier>  $references
     * @return string
     */
    public static function legalEntityUuid(Collection $references): string
    {
        return (string) self::reference($references, 'managingOrganization')?->value;
    }

    /**
     * UUID of the division the request is issued in.
     *
     * @param  Collection<int, Identifier>  $references
     * @return string
     */
    public static function divisionUuid(Collection $references): string
    {
        return (string) self::reference($references, 'division')?->value;
    }

    /**
     * UUIDs and types of the care plan and the activity the request is based on.
     *
     * @param  Collection<int, Identifier>  $references
     * @return list<array{uuid: string, type: string}>
     */
    public static function basedOn(Collection $references): array
    {
        return ServiceRequestDraftFormData::resources(
            $references->filter(static fn(Identifier $reference): bool => $reference->pivot->field === 'basedOn')->values(),
        );
    }

    /**
     * Name of the medication.
     *
     * @param  Collection<int, Identifier>  $references
     * @return string
     */
    public static function medicationName(Collection $references): string
    {
        return (string) self::reference($references, 'medicationReference')?->displayValue;
    }

    /**
     * Stored decimal as a number.
     *
     * @param  string|null  $value
     * @return float
     */
    public static function number(?string $value): float
    {
        return (float) $value;
    }

    /**
     * Volume of the primary package without insignificant zeros.
     *
     * @param  int|float|string  $value
     * @return string
     */
    public static function volume(int|float|string $value): string
    {
        return (string) (float) $value;
    }

    /**
     * UUID of the chosen medical program, an empty string for the default one.
     *
     * @param  string|null  $programId
     * @return string
     */
    public static function programId(?string $programId): string
    {
        return $programId === MedicationProgramPicker::DEFAULT_ID ? '' : (string) $programId;
    }

    /**
     * Length of the course in days, both the first and the last days included.
     *
     * @param  CarbonInterface|null  $startedAt
     * @param  MedicationRequestRequest  $request
     * @return int
     */
    public static function durationDays(?CarbonInterface $startedAt, MedicationRequestRequest $request): int
    {
        return $startedAt === null || $request->endedAt === null ? 1 : (int) $startedAt->diffInDays($request->endedAt) + 1;
    }

    /**
     * Unit of the medication.
     *
     * @param  Collection<int, DosageInstruction>  $instructions
     * @return string
     */
    public static function unit(Collection $instructions): string
    {
        return (string) ($instructions->first()?->maxDosePerAdministration['code'] ?? '');
    }

    /**
     * Signature without the mark of an exceeded daily dose.
     *
     * @param  Collection<int, DosageInstruction>  $instructions
     * @return string
     */
    public static function signature(Collection $instructions): string
    {
        return Str::of((string) $instructions->first()?->text)->chopStart(MedicationRequestDraftForm::DOSE_EXCESS_MARK)->trim()->toString();
    }

    /**
     * Instruction for the patient.
     *
     * @param  Collection<int, DosageInstruction>  $instructions
     * @return string
     */
    public static function patientInstruction(Collection $instructions): string
    {
        return (string) $instructions->first()?->patientInstruction;
    }

    /**
     * The highest dose taken at once.
     *
     * @param  Collection<int, DosageInstruction>  $instructions
     * @return float|null
     */
    public static function singleDose(Collection $instructions): ?float
    {
        return $instructions->first()?->maxDosePerAdministration['value'] ?? null;
    }

    /**
     * The highest dose a day.
     *
     * @param  Collection<int, DosageInstruction>  $instructions
     * @return float|null
     */
    public static function dailyDose(Collection $instructions): ?float
    {
        return $instructions->first()?->maxDosePerPeriod['numerator']['value'] ?? null;
    }

    /**
     * Whether the doctor has confirmed an exceeded daily dose.
     *
     * @param  Collection<int, DosageInstruction>  $instructions
     * @return bool
     */
    public static function isDoseExcessConfirmed(Collection $instructions): bool
    {
        return str_starts_with((string) $instructions->first()?->text, MedicationRequestDraftForm::DOSE_EXCESS_MARK);
    }

    /**
     * Stored reference of the field, null when there is none.
     *
     * @param  Collection<int, Identifier>  $references
     * @param  string  $field
     * @return Identifier|null
     */
    protected static function reference(Collection $references, string $field): ?Identifier
    {
        return $references->first(static fn(Identifier $reference): bool => $reference->pivot->field === $field);
    }
}
