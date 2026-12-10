<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\queue;

use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Queue as QueueHelper;
use craft\queue\jobs\Proxy;
use craft\queue\Queue;
use yii\queue\JobInterface;
use yii\queue\sqs\Queue as SqsQueue;

/**
 * Schedules Craft queue jobs without exceeding a bounded proxy delay.
 *
 * @since 5.38.0
 */
final class PortableQueueScheduler
{
    private const SQS_MAX_DELAY = 900;

    /**
     * Schedule a job after a relative delay.
     *
     * @param list<string> $identityTokens Serialized-payload tokens that identify every row in the schedule
     */
    public static function push(
        JobInterface $job,
        int $delay,
        array $identityTokens,
        string $mutexName,
        int $mutexTimeout = 5,
        ?int $priority = null,
        ?int $ttr = null,
        ?Queue $queue = null,
    ): ?string {
        if ($delay < 0) {
            throw new \InvalidArgumentException('Queue delay must be zero or greater.');
        }

        return self::pushAt(
            job: $job,
            targetTimestamp: DateTimeHelper::currentTimeStamp() + $delay,
            identityTokens: $identityTokens,
            mutexName: $mutexName,
            mutexTimeout: $mutexTimeout,
            priority: $priority,
            ttr: $ttr,
            queue: $queue,
        );
    }

    /**
     * Schedule a job for an absolute Unix timestamp.
     *
     * @param list<string> $identityTokens Serialized-payload tokens that identify every row in the schedule
     */
    public static function pushAt(
        JobInterface $job,
        int $targetTimestamp,
        array $identityTokens,
        string $mutexName,
        int $mutexTimeout = 5,
        ?int $priority = null,
        ?int $ttr = null,
        ?Queue $queue = null,
    ): ?string {
        self::validateIdentity($identityTokens, $mutexName, $mutexTimeout);

        $queue ??= Craft::$app->getQueue();
        if (!$queue instanceof Queue) {
            throw new \RuntimeException('Portable queue scheduling requires Craft\'s database queue.');
        }

        return self::pushAtInternal(
            job: $job,
            targetTimestamp: $targetTimestamp,
            identityTokens: $identityTokens,
            mutexName: $mutexName,
            mutexTimeout: $mutexTimeout,
            priority: $priority,
            ttr: $ttr,
            queue: $queue,
            chainId: bin2hex(random_bytes(16)),
            delayLimit: self::delayLimit($queue),
        );
    }

    /**
     * Continue a serialized deferred handoff.
     *
     * @internal Queue runtime entry point used by {@see DeferredQueueJob}.
     */
    public static function continue(DeferredQueueJob $handoff, Queue $queue): void
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire($handoff->mutexName, $handoff->mutexTimeout)) {
            throw new \RuntimeException('Unable to acquire the portable queue schedule lock.');
        }

        try {
            $currentJobId = $queue->getJobId();
            // Another delivery can have advanced this wrapper since Craft reserved its payload.
            $payload = $queue->db->usePrimary(fn() => (new Query())
                ->select('job')->from($queue->tableName)->where(['id' => $currentJobId])->scalar($queue->db));
            if (!is_string($payload)) {
                return;
            }
            $stored = $queue->serializer->unserialize($payload);
            if (!$stored instanceof DeferredQueueJob || $stored->chainId !== $handoff->chainId || $stored->proxyNotified) {
                return;
            }

            $componentId = array_search($queue, Craft::$app->getComponents(false), true);
            if (!is_string($componentId)) {
                throw new \RuntimeException('Portable deferred queue jobs require a registered Craft queue.');
            }
            if ($queue->db->getTransaction() !== null) {
                throw new \RuntimeException('Deferred queue admission requires an independent database transaction.');
            }

            if ($stored->childId === null) {
                if (self::pendingIdentityExists($stored->identityTokens, $queue)) {
                    return;
                }

                self::admitChild($queue, $stored, $currentJobId, $componentId);
            }

            self::notifyChild($queue, $stored, $currentJobId, $componentId);
        } finally {
            $mutex->release($handoff->mutexName);
        }
    }

    private static function admitChild(Queue $queue, DeferredQueueJob $stored, string $currentJobId, string $componentId): void
    {
        $queue->db->transaction(function() use ($queue, $stored, $currentJobId, $componentId): void {
            // Use Craft's native DB enqueue, without publishing an uncommitted ID.
            $writer = new DeferredChildQueue($queue, $componentId);
            $stored->childId = self::pushAtInternal(
                job: $stored->job,
                targetTimestamp: $stored->targetTimestamp,
                identityTokens: $stored->identityTokens,
                mutexName: $stored->mutexName,
                mutexTimeout: $stored->mutexTimeout,
                priority: $stored->priority,
                ttr: $stored->ttr,
                queue: $writer,
                chainId: $stored->chainId,
                delayLimit: self::delayLimit($queue),
            );
            if ($stored->childId === null) {
                throw new \RuntimeException('Deferred child admission was declined.');
            }
            self::saveHandoff($queue, $currentJobId, $stored);
        });
    }

    private static function notifyChild(Queue $queue, DeferredQueueJob $stored, string $currentJobId, string $componentId): void
    {
        if ($queue->proxyQueue === null) {
            return;
        }
        $child = $queue->db->usePrimary(fn() => (new Query())->from($queue->tableName)
            ->select(['delay', 'timePushed', 'ttr', 'priority'])
            ->where(['id' => $stored->childId, 'fail' => false, 'timeUpdated' => null])->one($queue->db));
        if ($child === null) {
            return;
        }
        $delay = max(0, (int)$child['timePushed'] + (int)$child['delay'] - DateTimeHelper::currentTimeStamp());
        $proxy = new Proxy(['queue' => $componentId, 'jobId' => $stored->childId]);
        // Craft stores its default of 1024 even when no proxy priority was requested.
        $priority = (int)$child['priority'];
        $notificationId = QueueHelper::push(
            $proxy,
            $stored->priority === null && $priority === 1024 ? null : $priority,
            $delay,
            (int)$child['ttr'],
            $queue->proxyQueue,
        );
        if ($notificationId === null) {
            throw new \RuntimeException('Deferred child proxy notification was declined.');
        }
        $stored->proxyNotified = true;
        self::saveHandoff($queue, $currentJobId, $stored);
    }

    /**
     * @param list<string> $identityTokens
     */
    private static function pushAtInternal(
        JobInterface $job,
        int $targetTimestamp,
        array $identityTokens,
        string $mutexName,
        int $mutexTimeout,
        ?int $priority,
        ?int $ttr,
        Queue $queue,
        string $chainId,
        ?int $delayLimit,
    ): ?string {
        $remainingDelay = max(0, $targetTimestamp - DateTimeHelper::currentTimeStamp());

        if ($delayLimit === null || $remainingDelay <= $delayLimit) {
            return QueueHelper::push($job, $priority, $remainingDelay, $ttr, $queue);
        }

        $handoff = new DeferredQueueJob([
            'job' => $job,
            'targetTimestamp' => $targetTimestamp,
            'identityTokens' => $identityTokens,
            'mutexName' => $mutexName,
            'mutexTimeout' => $mutexTimeout,
            'priority' => $priority,
            'ttr' => $ttr,
            'chainId' => $chainId,
        ]);

        return QueueHelper::push($handoff, $priority, $delayLimit, $ttr, $queue);
    }

    private static function delayLimit(Queue $queue): ?int
    {
        return $queue->proxyQueue instanceof SqsQueue ? self::SQS_MAX_DELAY : null;
    }

    private static function saveHandoff(Queue $queue, string $id, DeferredQueueJob $handoff): void
    {
        $updated = $queue->db->createCommand()->update($queue->tableName, [
            'job' => $queue->serializer->serialize($handoff),
        ], ['id' => $id])->execute();
        if ($updated !== 1) {
            throw new \RuntimeException('The deferred queue wrapper disappeared during handoff.');
        }
    }

    /**
     * @param list<string> $identityTokens
     */
    private static function pendingIdentityExists(array $identityTokens, Queue $queue): bool
    {
        $query = (new Query())
            ->from($queue->tableName)
            ->where(['fail' => false, 'timeUpdated' => null]);

        foreach ($identityTokens as $token) {
            $query->andWhere(['like', 'job', $token]);
        }

        return $queue->db->usePrimary(fn() => $query->exists($queue->db));
    }

    /**
     * @param list<string> $identityTokens
     */
    private static function validateIdentity(array $identityTokens, string $mutexName, int $mutexTimeout): void
    {
        if ($identityTokens === []) {
            throw new \InvalidArgumentException('Portable queue identity tokens must not be empty.');
        }

        foreach ($identityTokens as $token) {
            if ($token === '') {
                throw new \InvalidArgumentException('Portable queue identity tokens must not be empty strings.');
            }
        }

        if ($mutexName === '') {
            throw new \InvalidArgumentException('Portable queue mutex name must not be empty.');
        }

        if ($mutexTimeout < 0) {
            throw new \InvalidArgumentException('Portable queue mutex timeout must be zero or greater.');
        }
    }
}
