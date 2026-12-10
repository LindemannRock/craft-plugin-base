<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\queue;

/**
 * Lets a job check worker reservations, including redelivery after lease expiry.
 *
 * @since 5.41.0
 */
interface ReservationAwareJobInterface
{
    /**
     * Called before execute() with the queue's one-based attempt number.
     * Throw to send a rejected reservation through normal queue error handling.
     */
    public function beforeExecuteAttempt(int $attempt): void;
}
