# Worker reservation checks

A worker can stop after a job changes data and before Craft acknowledges it. When the lease expires, Craft can reserve the same row again. Implement `lindemannrock\base\queue\ReservationAwareJobInterface` on jobs that need to decide whether another execution is safe. The worker must bootstrap Base, normally through your plugin’s `PluginHelper::bootstrap()`. The check also covers jobs pushed directly to Craft’s queue.

## Stop a job for manual retry

For a manual-only job that implements Yii’s `RetryableJobInterface`, add the reservation interface and these methods alongside the existing `execute()` and `getTtr()` methods.

```php
public function beforeExecuteAttempt(int $attempt): void
{
    if ($attempt > 1) {
        throw new \RuntimeException('This job requires a manual retry.');
    }
}

public function canRetry($attempt, $error): bool
{
    return false;
}
```

Base calls the check on the deserialized job before its body runs. Throwing passes the exception to the queue’s ordinary error path. Returning false from `canRetry()` leaves a failed row in Craft’s Queue Manager. After checking any work already performed, an operator can retry the row. Craft resets the count and the next reservation is attempt one.

## Allow a bounded number of attempts

For a three-attempt budget, allow reservations one through three. On reservation four, check whether this step still owns the operation before raising an exhaustion error. If a successor already owns the next step, let the existing stale-step guard in `execute()` return without work. Leave the successor available to run.

Handle a current step’s exhaustion in one place. For example, throw from the reservation check and let `canRetry()` record the terminal transition for the still-current step and return false. Make the transition conditional on ownership so it remains safe if a worker stops during failure handling. Exceptions from the body also reach `canRetry()` with their original error and attempt number.

The one-based attempt comes from the live reservation. A reservation after a retryable exception also advances this count. The number alone cannot tell you which effects completed. Keep sequence checks, ownership markers and recovery decisions in the consuming job. A payload queued before adoption receives the check when a worker loads the updated class. Implementations that add serialized properties should give them defaults compatible with older payloads.
