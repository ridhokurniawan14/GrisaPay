<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/** Pengingat pembayaran: tampil di GrisaKAD selama `days_visible` hari mulai `remind_on` (opsional berulang tiap bulan). */
class BillReminder extends Model
{
    protected $guarded = [];

    protected $casts = ['remind_on' => 'date', 'repeat_monthly' => 'boolean', 'is_active' => 'boolean', 'days_visible' => 'integer'];

    /** Tanggal mulai jendela tampil yang mencakup hari ini, atau null bila tidak sedang aktif. */
    public function windowStart(?CarbonInterface $today = null): ?Carbon
    {
        $today = Carbon::instance($today ?? now())->startOfDay();
        $first = $this->remind_on->copy()->startOfDay();

        if (! $this->is_active || $today->lt($first)) {
            return null;
        }

        $starts = [$first];

        if ($this->repeat_monthly) {
            foreach ([0, -1] as $back) { // bulan ini, dan bulan lalu (jendela bisa melewati pergantian bulan)
                $month = $today->copy()->startOfMonth()->addMonthsNoOverflow($back);
                $c = $month->copy()->day(min($first->day, $month->daysInMonth));

                if ($c->gte($first)) {
                    $starts[] = $c;
                }
            }
        }

        $found = null;

        foreach ($starts as $s) {
            if ($today->gte($s) && $today->lte($s->copy()->addDays(max(1, $this->days_visible) - 1)) && (! $found || $s->gt($found))) {
                $found = $s;
            }
        }

        return $found;
    }

    /** @return array{0: self, 1: Carbon}|null pengingat yang sedang aktif (mulai paling akhir) */
    public static function current(): ?array
    {
        $best = null;

        foreach (static::query()->where('is_active', true)->get() as $r) {
            $s = $r->windowStart();

            if ($s && (! $best || $s->gt($best[1]))) {
                $best = [$r, $s];
            }
        }

        return $best;
    }
}
