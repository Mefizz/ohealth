<?php

declare(strict_types=1);

namespace App\Rules\MedicalEvents;

use App\Rules\AfterOrEqualDateTime;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Ensure the period of a care plan does not end before it starts, applied to the end time.
 * The parent rule compares the moments when both dates and times are given; without a time
 * the dates alone are compared by the `after_or_equal:periodStart` rule of the end date.
 * The parent rule cannot parse a date or time in a wrong format, so such a value is left
 * to its own format rule instead of being compared. The error uses the message of the care plan module,
 * the same as the end date gets.
 */
readonly class CarePlanPeriodEnd extends AfterOrEqualDateTime
{
    /**
     * @param  string  $endDate  The end date of the period (d.m.Y).
     * @param  string  $startDate  The start date of the period (d.m.Y).
     * @param  string  $startTime  The start time of the period (H:i).
     */
    public function __construct(protected string $endDate, protected string $startDate, protected string $startTime)
    {
        parent::__construct($endDate, $startDate, $startTime);
    }

    /**
     * Run the validation rule.
     *
     * @param  string  $attribute
     * @param  mixed  $value  The end time (H:i).
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     * @return void
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $format = config('app.date_format').' H:i';

        if (!is_string($value)
            || !CarbonImmutable::canBeCreatedFromFormat($this->endDate.' '.$value, $format)
            || !CarbonImmutable::canBeCreatedFromFormat($this->startDate.' '.$this->startTime, $format)
        ) {
            return;
        }

        parent::validate($attribute, $value, static fn () => $fail(__('care-plan.period_end_before_start')));
    }
}
