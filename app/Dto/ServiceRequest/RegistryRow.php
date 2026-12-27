<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Enums\Person\ServiceRequestStatus;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Stored service request mapped to the values shown in the lists and on the card of an encounter.
 */
#[Map(source: ServiceRequestRequest::class)]
class RegistryRow
{
    #[Map(source: '[id]')]
    public int $id;

    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(if: false)]
    public string $kind = 'service_request';

    #[Map(source: '[requestNumber]', transform: [self::class, 'text'])]
    public string $requestNumber = '';

    #[Map(source: '[status]')]
    public string $status;

    #[Map(source: '[status]', transform: [ServiceRequestStatus::class, 'labelFor'])]
    public string $statusLabel;

    #[Map(source: '[status]', transform: [ServiceRequestStatus::class, 'colorFor'])]
    public string $statusBadge;

    #[Map(source: '[serviceId]', transform: [self::class, 'serviceName'])]
    public string $itemName;

    #[Map(source: '[quantity]', transform: [self::class, 'quantityLabel'])]
    public string $quantity;

    #[Map(source: '[startedAt]', transform: [self::class, 'date'])]
    public ?string $startedAt = null;

    #[Map(source: '[endedAt]', transform: [self::class, 'date'])]
    public ?string $endedAt = null;

    #[Map(source: '[startedAt]', transform: [self::class, 'periodLabel'])]
    public string $periodLabel;

    #[Map(source: '[programId]', transform: [self::class, 'programName'])]
    public string $programName;

    #[Map(source: '[category]', transform: [self::class, 'categoryLabel'])]
    public string $categoryLabel;

    #[Map(source: '[priority]', transform: [self::class, 'priorityLabel'])]
    public string $priorityLabel;

    #[Map(source: '[note]', transform: [self::class, 'text'])]
    public string $note = '';

    #[Map(source: '[patientInstruction]', transform: [self::class, 'text'])]
    public string $patientInstruction = '';

    #[Map(source: '[status]', transform: [self::class, 'isDraft'])]
    public bool $canSign;

    #[Map(source: '[status]', transform: [self::class, 'isActive'])]
    public bool $canOperate;

    #[Map(source: '[status]', transform: [self::class, 'isActive'])]
    public bool $canRecall;

    #[Map(source: '[status]', transform: [self::class, 'isActive'])]
    public bool $canCancel;

    #[Map(source: '[status]', transform: [self::class, 'isCompletable'])]
    public bool $canComplete;

    #[Map(source: '[status]', transform: [self::class, 'isEditable'])]
    public bool $canEdit;

    #[Map(if: false)]
    public string $basisLabel = '—';

    #[Map(if: false)]
    public ?int $encounterId = null;

    #[Map(if: false)]
    public ?int $activityId = null;

    #[Map(if: false)]
    public ?int $carePlanId = null;

    /**
     * Set the stored records the service request is issued on the basis of.
     *
     * @param  CarePlanActivity|null  $activity
     * @param  int|null  $encounterId
     * @return self
     */
    public function withBasis(?CarePlanActivity $activity, ?int $encounterId): self
    {
        $this->activityId = $activity?->id;
        $this->carePlanId = $activity?->carePlanId;
        $this->encounterId = $encounterId;
        $this->basisLabel = match (true) {
            $activity !== null => __('care-plan.care_plan'),
            $encounterId !== null => __('encounters.label'),
            default => '—',
        };

        return $this;
    }

    /**
     * Trimmed text, an empty string when there is none.
     *
     * @param  string|null  $text
     * @return string
     */
    public static function text(?string $text): string
    {
        return trim((string) $text);
    }

    /**
     * Date of the stored moment, null when there is none.
     *
     * @param  CarbonInterface|null  $moment
     * @return string|null
     */
    public static function date(?CarbonInterface $moment): ?string
    {
        return $moment?->toDateString();
    }

    /**
     * Quantity without insignificant zeros.
     *
     * @param  string|null  $quantity
     * @return string
     */
    public static function quantityLabel(?string $quantity): string
    {
        return blank($quantity) ? '—' : (string) round((float) $quantity, 2);
    }

    /**
     * Period the service request is valid in.
     *
     * @param  CarbonInterface|null  $startedAt
     * @param  ServiceRequestRequest  $serviceRequest
     * @return string
     */
    public static function periodLabel(?CarbonInterface $startedAt, ServiceRequestRequest $serviceRequest): string
    {
        if ($startedAt === null) {
            return '—';
        }

        $start = $startedAt->format('d.m.Y');

        return $serviceRequest->endedAt === null
            ? __('referrals.registry.period_from', ['date' => $start])
            : $start . ' — ' . $serviceRequest->endedAt->format('d.m.Y');
    }

    /**
     * Name of the service, the category when the service is not in the dictionary.
     *
     * @param  string|null  $serviceId
     * @param  ServiceRequestRequest  $serviceRequest
     * @return string
     */
    public static function serviceName(?string $serviceId, ServiceRequestRequest $serviceRequest): string
    {
        if (filled($serviceId) && !Str::isUuid($serviceId)) {
            return $serviceId;
        }

        $names = once(static fn (): array => dictionary()->services()->flattened()->pluck('name', 'id')->all());
        $category = self::categoryLabel($serviceRequest->category);

        return $names[$serviceId ?? ''] ?? ($category === '—' ? __('patients.service') : $category);
    }

    /**
     * Name of the medical program, its identifier when the program is not in the dictionary.
     *
     * @param  string|null  $programId
     * @param  ServiceRequestRequest  $serviceRequest
     * @return string
     */
    public static function programName(?string $programId, ServiceRequestRequest $serviceRequest): string
    {
        if (blank($programId)) {
            return __('referrals.registry.program_not_specified');
        }

        $displayValue = self::text($serviceRequest->programReference?->displayValue);

        if ($displayValue !== '' && strtolower($displayValue) !== 'null') {
            return $displayValue;
        }

        $names = once(static fn (): array => dictionary()->medicalPrograms()->pluck('name', 'id')->all());

        return $names[$programId] ?? $programId;
    }

    /**
     * Name of the category, its code when there is no translation.
     *
     * @param  CodeableConcept|null  $category
     * @return string
     */
    public static function categoryLabel(?CodeableConcept $category): string
    {
        $code = strtolower((string) ($category?->coding->first()?->code ?? $category?->text));
        $key = 'care-plan.referral_category.' . match ($code) {
            'counselling' => 'counseling',
            'laboratory' => 'laboratory_procedure',
            'transfer_of_care' => 'transfer',
            default => $code,
        };

        return match (true) {
            $code === '' => '—',
            Lang::has($key) => __($key),
            default => $code,
        };
    }

    /**
     * Name of the priority, its code when there is no translation.
     *
     * @param  CodeableConcept|null  $priority
     * @return string
     */
    public static function priorityLabel(?CodeableConcept $priority): string
    {
        $code = strtolower((string) $priority?->text);
        $key = "care-plan.referral_priority.$code";

        return match (true) {
            $code === '' => '—',
            Lang::has($key) => __($key),
            default => $code,
        };
    }

    /**
     * Whether the service request is not signed yet and nothing is being submitted.
     *
     * @param  string  $status
     * @param  ServiceRequestRequest  $serviceRequest
     * @return bool
     */
    public static function isDraft(string $status, ServiceRequestRequest $serviceRequest): bool
    {
        return in_array(strtolower($status), [ServiceRequestStatus::DRAFT->value, ServiceRequestStatus::NEW->value], true)
            && !$serviceRequest->isSubmissionPending();
    }

    /**
     * Whether the service request is active and nothing is being submitted.
     *
     * @param  string  $status
     * @param  ServiceRequestRequest  $serviceRequest
     * @return bool
     */
    public static function isActive(string $status, ServiceRequestRequest $serviceRequest): bool
    {
        return strtolower($status) === ServiceRequestStatus::ACTIVE->value && !$serviceRequest->isSubmissionPending();
    }

    /**
     * Whether the service request is in work and nothing is being submitted.
     *
     * @param  string  $status
     * @param  ServiceRequestRequest  $serviceRequest
     * @return bool
     */
    public static function isCompletable(string $status, ServiceRequestRequest $serviceRequest): bool
    {
        return $serviceRequest->isInWork() && !$serviceRequest->isSubmissionPending();
    }

    /**
     * Whether the service request is an unsigned draft of the user.
     *
     * @param  string  $status
     * @param  ServiceRequestRequest  $serviceRequest
     * @return bool
     */
    public static function isEditable(string $status, ServiceRequestRequest $serviceRequest): bool
    {
        return (bool) $serviceRequest->requestAuthor && $serviceRequest->isEditableRequest();
    }
}
