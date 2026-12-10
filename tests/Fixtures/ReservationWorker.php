<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

// Run one named reservation in a freshly bootstrapped Craft console process.
use craft\helpers\DateTimeHelper;
use craft\queue\Queue;

[, $projectRoot, $channel, $id, $timestamp, $mode] = $argv;
require $projectRoot . '/bootstrap.php';
require $projectRoot . '/vendor/craftcms/cms/bootstrap/console.php';
require_once __DIR__ . '/RecordingQueueJob.php';
require_once __DIR__ . '/AttemptLimitedJob.php';

$queue = new Queue(['channel' => $channel]);
DateTimeHelper::pause(new DateTime('@' . $timestamp));
if ($mode === 'interrupt') {
    $queue->on(Queue::EVENT_AFTER_EXEC, static function(): void {
        // Leave the real reservation unacknowledged after the body commits its work.
        exit(75);
    });
}
exit($queue->executeJob($id) ? 0 : 2);
