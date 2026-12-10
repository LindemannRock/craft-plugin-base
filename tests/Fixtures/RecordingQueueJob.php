<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\tests\Fixtures;

use craft\queue\BaseJob;

/**
 * @since 5.41.0
 */
class RecordingQueueJob extends BaseJob
{
    public string $directory;

    public function execute($queue): void
    {
        file_put_contents($this->directory . '/events', "execute\n", FILE_APPEND);
    }
}
