<?php
/**
 * LindemannRock Base Module for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\base\tests\Integration;

use Craft;
use craft\db\Query;
use craft\queue\Queue;
use lindemannrock\base\testing\IntegrationTestCase;
use lindemannrock\base\tests\Fixtures\AttemptLimitedJob;
use lindemannrock\base\tests\Fixtures\RecordingQueueJob;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/Fixtures/RecordingQueueJob.php';
require_once dirname(__DIR__) . '/Fixtures/AttemptLimitedJob.php';

/**
 * @since 5.41.0
 */
final class QueueReservationTest extends IntegrationTestCase
{
    private Queue $queue;
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = $this->createTrackedTempDirectory('base-reservation-');
        $this->queue = new Queue(['channel' => 'base-reservation-' . bin2hex(random_bytes(8))]);
    }

    protected function cleanupExternalState(): void
    {
        if (isset($this->queue)) {
            $this->queue->db->createCommand()->delete($this->queue->tableName, ['channel' => $this->queue->channel])->execute();
        }
    }

    public function testManualOnlyJobStopsAfterWorkerLossUntilExplicitRetry(): void
    {
        // A job queued before adoption has no serialized retry-policy field.
        $job = new AttemptLimitedJob(['directory' => $this->directory]);
        unset($job->limit);
        $id = (string)$this->queue->push($job);
        $this->work($id, interrupt: true);
        $this->work($id);
        $this->assertFailed($id, 'Reservation budget exhausted');
        $this->queue->retry($id);
        $this->work($id);
        self::assertSame(['reserve 1', 'execute', 'reserve 2', 'error 2 Reservation budget exhausted', 'terminal', 'reserve 1', 'execute'], $this->events());
        self::assertSame([], $this->rows());
    }

    public function testBoundedJobExecutesThreeReservationsAndHandlesExhaustionOnce(): void
    {
        $id = $this->push(3);
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->work($id, interrupt: true);
        }
        $this->work($id);
        $this->assertFailed($id, 'Reservation budget exhausted');
        self::assertFalse($this->queue->executeJob($id));
        self::assertSame(['reserve 1', 'execute', 'reserve 2', 'execute', 'reserve 3', 'execute', 'reserve 4', 'error 4 Reservation budget exhausted', 'terminal'], $this->events());
    }

    public function testOrdinaryExceptionUsesConsumerRetryPolicy(): void
    {
        $id = $this->push(3);
        touch($this->directory . '/throw');
        $this->work($id);
        unlink($this->directory . '/throw');
        $this->work($id);
        self::assertSame(['reserve 1', 'execute', 'error 1 Processing failed', 'reserve 2', 'execute'], $this->events());
        self::assertSame([], $this->rows());
    }

    public function testExhaustedSupersededStepPreservesItsAdmittedSuccessor(): void
    {
        $id = $this->push(3);
        $this->work($id, interrupt: true);
        $this->work($id, interrupt: true);
        touch($this->directory . '/advance');
        $this->work($id, interrupt: true);
        $child = file_get_contents($this->directory . '/successor');
        self::assertIsString($child);
        $this->work($id);
        self::assertSame([$child], array_map('strval', array_column($this->rows(), 'id')));
        $this->work($child);
        self::assertSame(['reserve 1', 'execute', 'reserve 2', 'execute', 'reserve 3', 'execute', 'reserve 4', 'execute'], $this->events());
        self::assertSame([], $this->rows());
    }

    public function testUnrelatedJobRunsAgainAfterLeaseExpiry(): void
    {
        $id = (string)$this->queue->ttr(60)->push(new RecordingQueueJob(['directory' => $this->directory]));
        $this->work($id, interrupt: true);
        $this->work($id);
        self::assertSame(['execute', 'execute'], $this->events());
        self::assertSame([], $this->rows());
    }

    private function push(int $limit): string
    {
        return (string)$this->queue->push(new AttemptLimitedJob(['directory' => $this->directory, 'limit' => $limit]));
    }

    private function work(string $id, bool $interrupt = false): void
    {
        // Craft writes lease timestamps from wall time. Advance only this worker's
        // scheduling clock, on its private channel, beyond the fixture's TTR.
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__) . '/Fixtures/ReservationWorker.php',
            Craft::getAlias('@root'),
            $this->queue->channel,
            $id,
            (string)(time() + 61),
            $interrupt ? 'interrupt' : 'finish',
        ]);
        self::assertSame($interrupt ? 75 : 0, $process->run(), $process->getOutput() . $process->getErrorOutput());
    }

    private function assertFailed(string $id, string $error): void
    {
        $details = $this->queue->getJobDetails($id);
        self::assertSame(Queue::STATUS_FAILED, $details['status']);
        self::assertSame($error, $details['error']);
    }

    private function events(): array
    {
        return file($this->directory . '/events', FILE_IGNORE_NEW_LINES);
    }

    private function rows(): array
    {
        return (new Query())->from($this->queue->tableName)->where(['channel' => $this->queue->channel])->all();
    }
}
