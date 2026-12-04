<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace SprykerTest\Zed\SymfonyScheduler\Communication;

use ArrayObject;
use Codeception\Test\Unit;
use Generated\Shared\Transfer\SchedulerJobStatusTransfer;
use RuntimeException;
use Spryker\Client\SymfonyScheduler\Lock\AcquiredLockRegistryInterface;
use Spryker\Client\SymfonyScheduler\Message\CommandMessage;
use Spryker\Client\SymfonyScheduler\MessageHandler\CommandHandler;
use Spryker\Client\SymfonyScheduler\Reader\CronJobConfigReaderInterface;
use Spryker\Client\SymfonyScheduler\Reader\JobStateReaderInterface;
use Spryker\Client\SymfonyScheduler\SymfonySchedulerConfig as SymfonySchedulerClientConfig;
use Spryker\Client\SymfonyScheduler\Writer\JobStatusWriterInterface;
use Spryker\Shared\SymfonyScheduler\SymfonySchedulerConfig;

/**
 * Auto-generated group annotations
 *
 * @group SprykerTest
 * @group Zed
 * @group SymfonyScheduler
 * @group Communication
 * @group CommandHandlerTest
 * Add your own group annotations below this line
 */
class CommandHandlerTest extends Unit
{
    /**
     * @var string
     */
    protected const TEST_JOB_NAME = 'test-job';

    protected const int MAX_SECONDS_FOR_A_STOPPED_COMMAND = 30;

    protected const float SHORT_LOCK_TTL_SECONDS = 0.3;

    protected const int LARGE_OUTPUT_BYTES = 500000;

    public function testInvokeWritesRunningThenSuccessForSuccessfulCommand(): void
    {
        // Arrange
        // Act
        $savedTransfers = $this->runCommand('true');

        // Assert
        $this->assertCount(2, $savedTransfers);

        $this->assertSame(SymfonySchedulerConfig::STATUS_RUNNING, $savedTransfers[0]->getStatus());
        $this->assertSame(static::TEST_JOB_NAME, $savedTransfers[0]->getName());
        $this->assertNotNull($savedTransfers[0]->getStartedAt());
        $this->assertNotNull($savedTransfers[0]->getWorkerName());

        $this->assertSame(SymfonySchedulerConfig::STATUS_SUCCESS, $savedTransfers[1]->getStatus());
        $this->assertNotNull($savedTransfers[1]->getFinishedAt());
        $this->assertNull($savedTransfers[1]->getErrorMessage());
    }

    /**
     * The worker treats a non-empty handler result as failure output and ends with a non-zero exit code.
     */
    public function testInvokeReturnsNoResultForSuccessfulCommand(): void
    {
        // Arrange
        $commandHandler = $this->createCommandHandler(new ArrayObject());

        // Act
        $result = $commandHandler($this->createCommandMessage('echo done'));

        // Assert
        $this->assertNull($result);
    }

    public function testInvokeReturnsCommandAndOutputForFailingCommand(): void
    {
        // Arrange
        $commandHandler = $this->createCommandHandler(new ArrayObject());

        // Act
        $result = $commandHandler($this->createCommandMessage('echo broken; exit 1'));

        // Assert
        $this->assertStringContainsString('echo broken; exit 1', (string)$result);
        $this->assertStringContainsString('broken', (string)$result);
    }

    public function testInvokeWritesErrorForFailingCommand(): void
    {
        // Arrange
        // Act
        $savedTransfers = $this->runCommand('exit 1');

        // Assert
        $this->assertCount(2, $savedTransfers);
        $this->assertSame(SymfonySchedulerConfig::STATUS_RUNNING, $savedTransfers[0]->getStatus());
        $this->assertSame(SymfonySchedulerConfig::STATUS_ERROR, $savedTransfers[1]->getStatus());
        $this->assertNotNull($savedTransfers[1]->getFinishedAt());
    }

    public function testInvokeStopsACommandThatExceedsItsTimeoutAndWritesError(): void
    {
        // Arrange
        $startedAt = microtime(true);

        // Act
        $savedTransfers = $this->runCommand('sleep 60', false, 1);

        // Assert
        $this->assertLessThan(static::MAX_SECONDS_FOR_A_STOPPED_COMMAND, microtime(true) - $startedAt);
        $this->assertSame(SymfonySchedulerConfig::STATUS_ERROR, $savedTransfers[1]->getStatus());
        $this->assertStringContainsString('timeout', (string)$savedTransfers[1]->getErrorMessage());
    }

    public function testInvokeRefreshesTheAcquiredLocksWhileTheCommandRuns(): void
    {
        // Arrange
        $acquiredLockRegistryMock = $this->createMock(AcquiredLockRegistryInterface::class);
        $acquiredLockRegistryMock->expects($this->atLeastOnce())->method('refreshAcquiredLocks');
        $commandHandler = $this->createCommandHandler(new ArrayObject(), false, 300, $acquiredLockRegistryMock, $this->createShortLockTtlConfigMock());

        // Act
        $commandHandler($this->createCommandMessage('sleep 1'));
    }

    public function testInvokeDoesNotRefreshTheAcquiredLocksBeforeAThirdOfTheLockTtlPasses(): void
    {
        // Arrange
        $acquiredLockRegistryMock = $this->createMock(AcquiredLockRegistryInterface::class);
        $acquiredLockRegistryMock->expects($this->never())->method('refreshAcquiredLocks');
        $commandHandler = $this->createCommandHandler(new ArrayObject(), false, 300, $acquiredLockRegistryMock);

        // Act
        $commandHandler($this->createCommandMessage('sleep 1'));
    }

    public function testInvokeStopsTheCommandAndWritesErrorWhenThePollLoopThrows(): void
    {
        // Arrange
        $savedTransfers = new ArrayObject();
        $commandHandler = $this->createCommandHandler($savedTransfers, false, 300, $this->createFailingAcquiredLockRegistryMock(1), $this->createShortLockTtlConfigMock());
        $startedAt = microtime(true);

        // Act
        $this->runIgnoringException(fn () => $commandHandler($this->createCommandMessage('sleep 60')));

        // Assert
        $this->assertLessThan(static::MAX_SECONDS_FOR_A_STOPPED_COMMAND, microtime(true) - $startedAt);
        $this->assertSame(SymfonySchedulerConfig::STATUS_ERROR, $savedTransfers[1]->getStatus());
        $this->assertSame('lock store is down', $savedTransfers[1]->getErrorMessage());
    }

    public function testInvokeDoesNotReportTheOutputOfAPreviousRunThatThrew(): void
    {
        // Arrange
        $commandHandler = $this->createCommandHandler(new ArrayObject(), false, 300, $this->createFailingAcquiredLockRegistryMock(1), $this->createShortLockTtlConfigMock());
        $this->runIgnoringException(fn () => $commandHandler($this->createCommandMessage('echo stale-output; exec sleep 60')));

        // Act
        $result = $commandHandler($this->createCommandMessage('exit 1'));

        // Assert
        $this->assertStringNotContainsString('stale-output', (string)$result);
    }

    public function testInvokeKeepsOnlyTheTailOfALargeOutput(): void
    {
        // Arrange
        $commandHandler = $this->createCommandHandler(new ArrayObject());

        // Act
        $result = $commandHandler($this->createCommandMessage(sprintf("head -c %d /dev/zero | tr '\\0' a; echo last-line; exit 1", static::LARGE_OUTPUT_BYTES)));

        // Assert
        $this->assertLessThan(static::LARGE_OUTPUT_BYTES, strlen((string)$result));
        $this->assertStringContainsString('last-line', (string)$result);
    }

    /**
     * The test runner stops on SIGTERM, so its handler is replaced while the command runs.
     */
    public function testInvokeReleasesTheAcquiredLocksWhenTheWorkerReceivesSigterm(): void
    {
        // Arrange
        $acquiredLockRegistryMock = $this->createMock(AcquiredLockRegistryInterface::class);
        $acquiredLockRegistryMock->expects($this->once())->method('releaseAcquiredLocks');
        $commandHandler = $this->createCommandHandler(new ArrayObject(), false, 300, $acquiredLockRegistryMock);
        $startedAt = microtime(true);

        // Act
        $this->runWithSigtermIgnored(function () use ($commandHandler): void {
            $commandHandler($this->createCommandMessage('kill -TERM $PPID; exec sleep 60'));
        });

        // Assert
        $this->assertLessThan(static::MAX_SECONDS_FOR_A_STOPPED_COMMAND, microtime(true) - $startedAt);
    }

    public function testInvokeReleasesTheAcquiredLocksAndCallsThePreviousHandlerOnSigint(): void
    {
        // Arrange
        $acquiredLockRegistryMock = $this->createMock(AcquiredLockRegistryInterface::class);
        $acquiredLockRegistryMock->expects($this->once())->method('releaseAcquiredLocks');
        $commandHandler = $this->createCommandHandler(new ArrayObject(), false, 300, $acquiredLockRegistryMock);
        $receivedSignals = new ArrayObject();
        $previousHandler = function (int $signal) use ($receivedSignals): void {
            $receivedSignals->append($signal);
        };

        // Act
        $handlerAfterRun = $this->runWithSigintHandler($previousHandler, function () use ($commandHandler): void {
            $commandHandler($this->createCommandMessage('kill -INT $PPID; exec sleep 60'));
        });

        // Assert
        $this->assertSame([SIGINT], $receivedSignals->getArrayCopy());
        $this->assertSame($previousHandler, $handlerAfterRun);
    }

    /**
     * The default action of SIGINT stops the test runner, so the test records the raised signal instead.
     */
    public function testInvokeRaisesTheSignalAgainWhenThePreviousHandlerIsTheDefaultAction(): void
    {
        // Arrange
        $raisedSignals = new ArrayObject();
        $commandHandler = $this->createSignalRecordingCommandHandler($raisedSignals);

        // Act
        $this->runWithSigintHandler(SIG_DFL, function () use ($commandHandler): void {
            $commandHandler($this->createCommandMessage('kill -INT $PPID; exec sleep 60'));
        });

        // Assert
        $this->assertSame([SIGINT], $raisedSignals->getArrayCopy());
    }

    public function testInvokeSkipsExecutionWhenJobIsDisabled(): void
    {
        // Arrange
        $markerPath = tempnam(sys_get_temp_dir(), 'scheduler-sync-disabled-');
        $this->assertNotFalse($markerPath);
        unlink($markerPath);

        // Act
        $savedTransfers = $this->runCommand(sprintf('touch %s', escapeshellarg($markerPath)), true);

        // Assert
        $this->assertSame([], $savedTransfers, 'A disabled job must not report a status.');
        $this->assertFileDoesNotExist($markerPath, 'A disabled job must not run its command.');
    }

    /**
     * @param string $command
     * @param bool $isJobDisabled
     * @param int $timeout
     *
     * @return array<\Generated\Shared\Transfer\SchedulerJobStatusTransfer>
     */
    protected function runCommand(string $command, bool $isJobDisabled = false, int $timeout = 300): array
    {
        $savedTransfers = new ArrayObject();
        $this->createCommandHandler($savedTransfers, $isJobDisabled, $timeout)($this->createCommandMessage($command));

        return $savedTransfers->getArrayCopy();
    }

    protected function createCommandMessage(string $command): CommandMessage
    {
        return (new CommandMessage())
            ->setCommand($command)
            ->setName(static::TEST_JOB_NAME);
    }

    /**
     * @param \ArrayObject<int, \Generated\Shared\Transfer\SchedulerJobStatusTransfer> $savedTransfers
     */
    protected function createCommandHandler(
        ArrayObject $savedTransfers,
        bool $isJobDisabled = false,
        int $timeout = 300,
        ?AcquiredLockRegistryInterface $acquiredLockRegistry = null,
        ?SymfonySchedulerClientConfig $symfonySchedulerConfig = null
    ): CommandHandler {
        $jobStatusWriterMock = $this->createMock(JobStatusWriterInterface::class);
        $jobStatusWriterMock
            ->method('saveJobStatus')
            ->willReturnCallback(function (SchedulerJobStatusTransfer $schedulerJobStatusTransfer) use ($savedTransfers): void {
                // The handler mutates one transfer instance; clone to snapshot its state at each save.
                $savedTransfers->append(clone $schedulerJobStatusTransfer);
            });

        $jobStateReaderMock = $this->createMock(JobStateReaderInterface::class);
        $jobStateReaderMock
            ->method('isJobDisabled')
            ->with(static::TEST_JOB_NAME)
            ->willReturn($isJobDisabled);

        $cronJobConfigReaderMock = $this->createMock(CronJobConfigReaderInterface::class);
        $cronJobConfigReaderMock
            ->method('getTimeout')
            ->with(static::TEST_JOB_NAME)
            ->willReturn($timeout);

        return new CommandHandler(
            $jobStatusWriterMock,
            $jobStateReaderMock,
            $cronJobConfigReaderMock,
            $acquiredLockRegistry ?? $this->createMock(AcquiredLockRegistryInterface::class),
            $symfonySchedulerConfig ?? new SymfonySchedulerClientConfig(),
        );
    }

    protected function runWithSigtermIgnored(callable $callback): void
    {
        $runnerHandler = pcntl_signal_get_handler(SIGTERM);
        pcntl_signal(SIGTERM, SIG_IGN);

        try {
            $callback();
        } finally {
            pcntl_signal(SIGTERM, $runnerHandler);
        }
    }

    protected function runWithSigintHandler(callable|int $handler, callable $callback): mixed
    {
        $runnerHandler = pcntl_signal_get_handler(SIGINT);
        pcntl_signal(SIGINT, $handler);

        try {
            $callback();

            return pcntl_signal_get_handler(SIGINT);
        } finally {
            pcntl_signal(SIGINT, $runnerHandler);
        }
    }

    protected function runIgnoringException(callable $callback): void
    {
        try {
            $callback();
        } catch (RuntimeException) {
            return;
        }

        $this->fail('The command handler must rethrow the exception of the poll loop.');
    }

    /**
     * @param \ArrayObject<int, int> $raisedSignals
     */
    protected function createSignalRecordingCommandHandler(ArrayObject $raisedSignals): CommandHandler
    {
        $cronJobConfigReaderMock = $this->createMock(CronJobConfigReaderInterface::class);
        $cronJobConfigReaderMock->method('getTimeout')->willReturn(300);

        $commandHandler = new class (
            $this->createMock(JobStatusWriterInterface::class),
            $this->createMock(JobStateReaderInterface::class),
            $cronJobConfigReaderMock,
            $this->createMock(AcquiredLockRegistryInterface::class),
            new SymfonySchedulerClientConfig(),
        ) extends CommandHandler {
            /**
             * @var \ArrayObject<int, int>
             */
            public ArrayObject $raisedSignals;

            protected function raiseSignal(int $signal): void
            {
                $this->raisedSignals->append($signal);
            }
        };
        $commandHandler->raisedSignals = $raisedSignals;

        return $commandHandler;
    }

    protected function createShortLockTtlConfigMock(): SymfonySchedulerClientConfig
    {
        $symfonySchedulerConfigMock = $this->createMock(SymfonySchedulerClientConfig::class);
        $symfonySchedulerConfigMock->method('getLockTTL')->willReturn(static::SHORT_LOCK_TTL_SECONDS);
        $symfonySchedulerConfigMock->method('getJobExecutionLockTtl')->willReturn(static::SHORT_LOCK_TTL_SECONDS);

        return $symfonySchedulerConfigMock;
    }

    protected function createFailingAcquiredLockRegistryMock(int $failingRefreshCount): AcquiredLockRegistryInterface
    {
        $refreshCount = new ArrayObject();
        $acquiredLockRegistryMock = $this->createMock(AcquiredLockRegistryInterface::class);
        $acquiredLockRegistryMock
            ->method('refreshAcquiredLocks')
            ->willReturnCallback(function () use ($refreshCount, $failingRefreshCount): void {
                $refreshCount->append(true);
                if ($refreshCount->count() <= $failingRefreshCount) {
                    throw new RuntimeException('lock store is down');
                }
            });

        return $acquiredLockRegistryMock;
    }
}
