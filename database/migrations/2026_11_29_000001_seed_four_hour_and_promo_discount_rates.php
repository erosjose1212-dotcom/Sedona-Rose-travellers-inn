<?php

use App\Services\DiscountService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach (DiscountService::RATES as $type => $rooms) {
            foreach ($rooms as $tier => $durations) {
                foreach (['4h', 'promo'] as $duration) {
                    if (! array_key_exists($duration, $durations)) {
                        continue;
                    }
                    DB::table('discount_rates')->insertOrIgnore([
                        'discount_type' => $type,
                        'room_tier' => $tier,
                        'duration' => $duration,
                        'amount' => $duration === 'promo'
                            ? (DB::table('discount_rates')->where(['discount_type' => $type, 'room_tier' => $tier, 'duration' => '3h'])->value('amount') ?? $durations[$duration])
                            : $durations[$duration],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Retain property-managed amounts when rolling back this additive data migration.
    }
};
