<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\tests\Fixtures;

use lindemannrock\base\queue\ReservationAwareJobInterface;
use RuntimeException;
use yii\queue\RetryableJobInterface;

/**
 * @since 5.41.0
 */
final class AttemptLimitedJob extends RecordingQueueJob implements ReservationAwareJobInterface, RetryableJobInterface
{
    public int $limit = 1;

    public function beforeExecuteAttempt(int $attempt): void
    {
        file_put_contents($this->directory . '/events', "reserve $attempt\n", FILE_APPEND);
        if ($attempt > $this->limit && !file_exists($this->directory . '/successor')) {
            throw new RuntimeException('Reservation budget exhausted');
        }
    }

    public function execute($queue): void
    {
        if (file_exists($this->directory . '/successor')) {
            return;
        }
        parent::execute($queue);
        if (file_exists($this->directory . '/throw')) {
            throw new RuntimeException('Processing failed');
        }
        if (file_exists($this->directory . '/advance')) {
            $id = $queue->push(new RecordingQueueJob(['directory' => $this->directory]));
            file_put_contents($this->directory . '/successor', (string)$id);
        }
    }

    public function getTtr(): int
    {
        return 60;
    }

    public function canRetry($attempt, $error): bool
    {
        file_put_contents($this->directory . '/events', "error $attempt " . $error->getMessage() . "\n", FILE_APPEND);
        if ($attempt < $this->limit) {
            return true;
        }
        file_put_contents($this->directory . '/events', "terminal\n", FILE_APPEND);
        return false;
    }
}
