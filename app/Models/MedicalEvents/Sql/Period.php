<?php

declare(strict_types=1);

namespace App\Models\MedicalEvents\Sql;

use App\Casts\EHealthTimestampCast;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Period extends Model
{
    protected $fillable = [
        'start',
        'end'
    ];

    protected $hidden = [
        'id',
        'periodable_type',
        'periodable_id',
        'created_at',
        'updated_at',
        'start_precision',
        'end_precision',
        'start_timezone',
        'end_timezone'
    ];

    protected $casts = [
        'start' => EHealthTimestampCast::class,
        'end' => EHealthTimestampCast::class
    ];

    public function periodable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Start and end of the period in the application timezone.
     *
     * @return array{start: CarbonImmutable|null, end: CarbonImmutable|null}
     */
    public function toLocal(): array
    {
        return array_map(
            static fn(?string $moment): ?CarbonImmutable => $moment === null
                ? null
                : CarbonImmutable::parse($moment, 'UTC')->setTimezone(config('app.timezone')),
            ['start' => $this->getRawOriginal('start'), 'end' => $this->getRawOriginal('end')],
        );
    }
}
