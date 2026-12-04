<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace Spryker\Client\SymfonyScheduler\Trigger;

use DateTimeImmutable;
use Spryker\Client\SymfonyScheduler\Reader\JobRunRequestReaderInterface;
use Symfony\Component\Scheduler\Trigger\AbstractDecoratedTrigger;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

/**
 * Wraps a cron trigger so an on-demand "run request" stored in Redis wins over the cron schedule:
 * when a request exists the job fires immediately, otherwise the inner cron trigger decides.
 * A job flagged to run on start fires the same way on the first call in the consumer process.
 */
class RunRequestAwareCronTrigger extends AbstractDecoratedTrigger
{
    protected const string IMMEDIATE_RUN_OFFSET = '+1 second';

    public function __construct(
        TriggerInterface $innerTrigger,
        protected JobRunRequestReaderInterface $jobRunRequestReader,
        protected string $jobName,
        protected bool $isStartRunPending = false
    ) {
        parent::__construct($innerTrigger);
    }

    public function getNextRunDate(DateTimeImmutable $run): ?DateTimeImmutable
    {
        if ($this->isStartRunPending) {
            $this->isStartRunPending = false;

            return $this->getImmediateRunDate($run);
        }

        if ($this->jobRunRequestReader->consumeRunRequest($this->jobName)) {
            return $this->getImmediateRunDate($run);
        }

        return $this->inner()->getNextRunDate($run);
    }

    protected function getImmediateRunDate(DateTimeImmutable $run): DateTimeImmutable
    {
        // The scheduler skips a run at or before its stored checkpoint as already done, and $run is that checkpoint.
        return $run->modify(static::IMMEDIATE_RUN_OFFSET);
    }

    public function __toString(): string
    {
        return (string)$this->inner();
    }
}
