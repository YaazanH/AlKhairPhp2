<?php

namespace App\Models\Landlord;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class SaasBackupSetting extends LandlordModel
{
    public const FREQUENCIES = ['hourly', 'daily', 'weekly', 'monthly'];

    // Divisors of 24 only, so "every N hours" lands on the same clock times every day.
    public const INTERVAL_HOURS = [1, 2, 3, 4, 6, 8, 12];

    protected $fillable = [
        'is_enabled',
        'frequency',
        'interval_hours',
        'weekday',
        'month_day',
        'run_at',
        'retention_count',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'interval_hours' => 'integer',
            'weekday' => 'integer',
            'month_day' => 'integer',
            'retention_count' => 'integer',
        ];
    }

    public static function current(): self
    {
        return static::query()->firstOrCreate(['id' => 1], [
            'is_enabled' => true,
            'frequency' => 'daily',
            'run_at' => '02:00:00',
            'retention_count' => 30,
        ]);
    }

    /** Called every minute by the scheduler; run_at is the anchor time (for hourly: the first slot of the day). */
    public function isDue(CarbonInterface $now): bool
    {
        $anchor = Carbon::parse($this->run_at, $now->getTimezone());
        if ($now->minute !== $anchor->minute) {
            return false;
        }

        return match ($this->frequency) {
            'hourly' => (($now->hour - $anchor->hour) % $this->interval_hours + $this->interval_hours) % $this->interval_hours === 0,
            'weekly' => $now->hour === $anchor->hour && $now->dayOfWeek === $this->weekday,
            'monthly' => $now->hour === $anchor->hour && $now->day === $this->month_day,
            default => $now->hour === $anchor->hour,
        };
    }
}
