<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Progress of the in-app guided tours, per user and tour.
 *
 * Onboarding is not critical: callers treat failures as "no progress".
 */
class OnboardingService
{
    public function saveProgress(int $userId, string $tourId, bool $completed, int $currentStep): void
    {
        $now = Carbon::now();
        DB::table('onboarding_progress')->updateOrInsert(
            ['user_id' => $userId, 'tour_id' => $tourId],
            [
                'completed' => $completed,
                'current_step' => $currentStep,
                'completed_at' => $completed ? $now : null,
                'updated_at' => $now,
            ]
        );
    }

    /**
     * @return array<string, object> Progress rows keyed by tour_id
     */
    public function getProgress(int $userId): array
    {
        return DB::table('onboarding_progress')
            ->where('user_id', $userId)
            ->get()
            ->keyBy('tour_id')
            ->all();
    }
}
