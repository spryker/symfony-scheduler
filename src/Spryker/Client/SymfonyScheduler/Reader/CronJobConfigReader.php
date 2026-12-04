<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace Spryker\Client\SymfonyScheduler\Reader;

use Spryker\Client\SymfonyScheduler\SymfonySchedulerConfig;

/**
 * Answers questions about a single cron job's settings, so the shape of the configuration array is
 * known in one place rather than at each site that needs to read it.
 */
class CronJobConfigReader implements CronJobConfigReaderInterface
{
    protected const string CRON_JOB_NO_LOCK_KEY = 'no_lock';

    protected const string CRON_JOB_SYNC_KEY = 'sync';

    protected const string CRON_JOB_RUN_ON_START_KEY = 'run_on_start';

    protected const string CRON_JOB_TIMEOUT_KEY = 'timeout';

    public function __construct(protected SymfonySchedulerConfig $symfonySchedulerConfig)
    {
    }

    public function isLockDisabled(string $name): bool
    {
        return $this->isFlagEnabled($name, static::CRON_JOB_NO_LOCK_KEY);
    }

    public function isSyncExecutionEnabled(string $name): bool
    {
        return $this->isFlagEnabled($name, static::CRON_JOB_SYNC_KEY);
    }

    public function isRunOnStartEnabled(string $name): bool
    {
        return $this->isFlagEnabled($name, static::CRON_JOB_RUN_ON_START_KEY);
    }

    public function getTimeout(string $name): int
    {
        $cronJob = $this->symfonySchedulerConfig->getCronJobs()[$name] ?? [];
        $timeout = (int)($cronJob[static::CRON_JOB_TIMEOUT_KEY] ?? 0);

        if ($timeout <= 0) {
            return $this->symfonySchedulerConfig->getDefaultJobTimeout();
        }

        return $timeout;
    }

    protected function isFlagEnabled(string $name, string $key): bool
    {
        $cronJob = $this->symfonySchedulerConfig->getCronJobs()[$name] ?? [];

        return ($cronJob[$key] ?? false) === true;
    }
}
