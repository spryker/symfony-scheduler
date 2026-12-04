<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace SprykerTest\Zed\SymfonyScheduler\Communication;

use Codeception\Test\Unit;
use Spryker\Client\SymfonyScheduler\Reader\CronJobConfigReader;
use Spryker\Client\SymfonyScheduler\SymfonySchedulerConfig;

/**
 * Auto-generated group annotations
 *
 * @group SprykerTest
 * @group Zed
 * @group SymfonyScheduler
 * @group Communication
 * @group CronJobConfigReaderTest
 * Add your own group annotations below this line
 */
class CronJobConfigReaderTest extends Unit
{
    protected const string LONG_JOB_NAME = 'queue-worker-start';

    protected const string DEFAULT_JOB_NAME = 'check-oms-timeouts';

    protected const int LONG_JOB_TIMEOUT = 640;

    protected const int DEFAULT_JOB_TIMEOUT = 300;

    protected const string ZERO_TIMEOUT_JOB_NAME = 'zero-timeout-job';

    protected const string NEGATIVE_TIMEOUT_JOB_NAME = 'negative-timeout-job';

    protected const string NON_NUMERIC_TIMEOUT_JOB_NAME = 'non-numeric-timeout-job';

    public function testReadsTheTimeoutAndRunOnStartOfAJobThatConfiguresThem(): void
    {
        // Arrange
        $cronJobConfigReader = $this->createCronJobConfigReader();

        // Act
        $timeout = $cronJobConfigReader->getTimeout(static::LONG_JOB_NAME);

        // Assert
        $this->assertSame(static::LONG_JOB_TIMEOUT, $timeout);
        $this->assertTrue($cronJobConfigReader->isRunOnStartEnabled(static::LONG_JOB_NAME));
    }

    public function testFallsBackToTheDefaultsForAJobThatConfiguresNothing(): void
    {
        // Arrange
        $cronJobConfigReader = $this->createCronJobConfigReader();

        // Act
        $timeout = $cronJobConfigReader->getTimeout(static::DEFAULT_JOB_NAME);

        // Assert
        $this->assertSame(static::DEFAULT_JOB_TIMEOUT, $timeout);
        $this->assertFalse($cronJobConfigReader->isRunOnStartEnabled(static::DEFAULT_JOB_NAME));
    }

    /**
     * @dataProvider provideJobsWithAnInvalidTimeout
     */
    public function testFallsBackToTheDefaultTimeoutForAJobWithAnInvalidTimeout(string $jobName): void
    {
        // Arrange
        $cronJobConfigReader = $this->createCronJobConfigReader();

        // Act
        $timeout = $cronJobConfigReader->getTimeout($jobName);

        // Assert
        $this->assertSame(static::DEFAULT_JOB_TIMEOUT, $timeout);
    }

    /**
     * @return array<string, array<string>>
     */
    public function provideJobsWithAnInvalidTimeout(): array
    {
        return [
            'zero' => [static::ZERO_TIMEOUT_JOB_NAME],
            'negative' => [static::NEGATIVE_TIMEOUT_JOB_NAME],
            'non-numeric' => [static::NON_NUMERIC_TIMEOUT_JOB_NAME],
        ];
    }

    protected function createCronJobConfigReader(): CronJobConfigReader
    {
        $symfonySchedulerConfigMock = $this->createMock(SymfonySchedulerConfig::class);
        $symfonySchedulerConfigMock->method('getDefaultJobTimeout')->willReturn(static::DEFAULT_JOB_TIMEOUT);
        $symfonySchedulerConfigMock->method('getCronJobs')->willReturn([
            static::LONG_JOB_NAME => [
                'command' => 'vendor/bin/console queue:worker:start',
                'schedule' => '* * * * *',
                'timeout' => static::LONG_JOB_TIMEOUT,
                'run_on_start' => true,
            ],
            static::DEFAULT_JOB_NAME => [
                'command' => 'vendor/bin/console oms:check-timeout',
                'schedule' => '* * * * *',
            ],
            static::ZERO_TIMEOUT_JOB_NAME => ['timeout' => 0],
            static::NEGATIVE_TIMEOUT_JOB_NAME => ['timeout' => -5],
            static::NON_NUMERIC_TIMEOUT_JOB_NAME => ['timeout' => 'abc'],
        ]);

        return new CronJobConfigReader($symfonySchedulerConfigMock);
    }
}
