<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class BusinessActivityService
{
    public const THROTTLE_MINUTES = 30;
    public const THROTTLE_SECONDS = 1800;

    /**
     * Record the business's last active timestamp at most once per 30 minutes.
     * Uses session fast-path first, then atomic cache lock, then a single-row
     * query-builder update to avoid model hydration and cache-invalidation overhead.
     */
    public function touch(?int $businessId): bool
    {
        if (!$businessId || $businessId <= 0) {
            return false;
        }

        $now = now();
        $nowTimestamp = $now->timestamp;
        $sessionKey = "business_last_active_at_{$businessId}";
        $hasSession = app()->bound('session') && session()->isStarted();

        // Fast-path: skip both cache and DB when this session already recorded activity within 30 minutes.
        if ($hasSession) {
            $sessionLastTracked = session($sessionKey);
            if ($sessionLastTracked !== null && ($nowTimestamp - (int) $sessionLastTracked) < self::THROTTLE_SECONDS) {
                return false;
            }
        }

        $cacheKey = "business_last_active_throttle_{$businessId}";

        // Cross-session guard: ensures multiple staff/POS/expert sessions only write once per 30 minutes.
        if (!Cache::add($cacheKey, $nowTimestamp, $now->copy()->addMinutes(self::THROTTLE_MINUTES))) {
            if ($hasSession) {
                $cachedTimestamp = Cache::get($cacheKey, $nowTimestamp);
                session([$sessionKey => (int) $cachedTimestamp]);
            }
            return false;
        }

        DB::table('businesses')
            ->where('id', $businessId)
            ->update(['last_active_at' => $now]);

        if ($hasSession) {
            session([$sessionKey => $nowTimestamp]);
        }

        return true;
    }
}
