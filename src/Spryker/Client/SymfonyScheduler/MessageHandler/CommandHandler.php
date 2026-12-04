<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace Spryker\Client\SymfonyScheduler\MessageHandler;

use DateTimeImmutable;
use DateTimeInterface;
use Generated\Shared\Transfer\SchedulerJobStatusTransfer;
use Monolog\Logger;
use Spryker\Client\SymfonyScheduler\Lock\AcquiredLockRegistryInterface;
use Spryker\Client\SymfonyScheduler\Message\CommandMessageInterface;
use Spryker\Client\SymfonyScheduler\Reader\CronJobConfigReaderInterface;
use Spryker\Client\SymfonyScheduler\Reader\JobStateReaderInterface;
use Spryker\Client\SymfonyScheduler\SymfonySchedulerConfig as SymfonySchedulerClientConfig;
use Spryker\Client\SymfonyScheduler\Writer\JobStatusWriterInterface;
use Spryker\Shared\Log\LoggerTrait;
use Spryker\Shared\SymfonyScheduler\SymfonySchedulerConfig;
use Symfony\Component\Process\Process;
use Throwable;

class CommandHandler
{
    use LoggerTrait;

    /**
     * @var array<int>
     */
    protected const array HANDLED_SIGNALS = [SIGTERM, SIGINT];

    protected const int STOP_TIMEOUT_SECONDS = 10;

    protected const int POLL_INTERVAL_MICROSECONDS = 100000;

    protected const int LOCK_REFRESHES_PER_TTL = 3;

    protected const int MAX_OUTPUT_BYTES = 65536;

    protected const string LOG_MESSAGE = 'Scheduler job executed.';

    protected const string LOG_KEY_NAME = 'name';

    protected const string LOG_KEY_COMMAND = 'command';

    protected const string LOG_KEY_EXIT_CODE = 'exitCode';

    protected const string LOG_KEY_STARTED_AT = 'startedAt';

    protected const string LOG_KEY_FINISHED_AT = 'finishedAt';

    protected const string LOG_KEY_PEAK_MEMORY_BYTES = 'peakMemoryBytes';

    protected const string LOG_KEY_OUTPUT = 'output';

    /**
     * The approximate peak memory is derived from the child process resident set size (RSS),
     * exposed by the Linux kernel in kilobytes via /proc/<pid>/status.
     */
    protected const string PROC_STATUS_PATH_PATTERN = '/proc/%d/status';

    protected const string PROC_STATUS_RSS_PATTERN = '/^VmRSS:\s+(\d+)\s+kB/m';

    protected const int BYTES_PER_KILOBYTE = 1024;

    protected const string TIMEOUT_MESSAGE_TEMPLATE = 'Scheduler job stopped after its timeout of %d seconds.';

    /**
     * @var array<string>
     */
    protected array $output = [];

    protected int $outputBytes = 0;

    public function __construct(
        protected JobStatusWriterInterface $jobStatusWriter,
        protected JobStateReaderInterface $jobStateReader,
        protected CronJobConfigReaderInterface $cronJobConfigReader,
        protected AcquiredLockRegistryInterface $acquiredLockRegistry,
        protected SymfonySchedulerClientConfig $symfonySchedulerConfig
    ) {
    }

    public function __invoke(CommandMessageInterface $commandMessage): ?string
    {
        // The disabled state is applied here rather than by pausing the job's transport, so the schedule
        // keeps advancing its checkpoint and re-enabling the job does not replay the disabled period.
        if ($this->jobStateReader->isJobDisabled((string)$commandMessage->getName())) {
            return null;
        }

        $this->resetOutput();
        $startedAt = new DateTimeImmutable();
        $schedulerJobStatusTransfer = $this->createRunningJobStatusTransfer($commandMessage, $startedAt);
        $this->jobStatusWriter->saveJobStatus($schedulerJobStatusTransfer);

        $process = Process::fromShellCommandline($commandMessage->getCommand());
        $timeout = $this->cronJobConfigReader->getTimeout((string)$commandMessage->getName());

        $previousHandlers = $this->installSignalHandlers($process);
        $peakMemoryBytes = 0;

        try {
            $process->start(function ($type, $buffer): void {
                $this->appendOutput($buffer);
            });

            $pid = $process->getPid();
            $deadline = microtime(true) + $timeout;
            $lockRefreshInterval = $this->getLockRefreshInterval();
            $nextLockRefreshAt = microtime(true) + $lockRefreshInterval;

            while ($process->isRunning() && microtime(true) < $deadline) {
                $peakMemoryBytes = max($peakMemoryBytes, $this->readProcessMemoryUsage($pid));
                $nextLockRefreshAt = $this->refreshLocksWhenDue($nextLockRefreshAt, $lockRefreshInterval);
                usleep(static::POLL_INTERVAL_MICROSECONDS);
            }

            $this->stopTimedOutProcess($process, $timeout);
        } catch (Throwable $throwable) {
            $this->failRunningJob($process, $schedulerJobStatusTransfer, $throwable);

            throw $throwable;
        } finally {
            $this->restoreSignalHandlers($previousHandlers);
        }

        $isSuccessful = $process->isSuccessful();
        $finishedAt = new DateTimeImmutable();
        $result = $this->prepareResult($isSuccessful);

        $this->updateFinishedJobStatus($schedulerJobStatusTransfer, $isSuccessful, $result, $finishedAt);
        $this->jobStatusWriter->saveJobStatus($schedulerJobStatusTransfer);

        $this->logExecution($commandMessage, $process, $startedAt, $finishedAt, $peakMemoryBytes);

        $this->resetOutput();

        if ($isSuccessful) {
            return null;
        }

        return sprintf('%s %s', $commandMessage->getCommand(), $result);
    }

    protected function getLockRefreshInterval(): float
    {
        $lowestLockTtl = min($this->symfonySchedulerConfig->getLockTTL(), $this->symfonySchedulerConfig->getJobExecutionLockTtl());

        return $lowestLockTtl / static::LOCK_REFRESHES_PER_TTL;
    }

    protected function refreshLocksWhenDue(float $nextLockRefreshAt, float $lockRefreshInterval): float
    {
        if (microtime(true) < $nextLockRefreshAt) {
            return $nextLockRefreshAt;
        }

        $this->acquiredLockRegistry->refreshAcquiredLocks();

        return microtime(true) + $lockRefreshInterval;
    }

    protected function failRunningJob(Process $process, SchedulerJobStatusTransfer $schedulerJobStatusTransfer, Throwable $throwable): void
    {
        if ($process->isRunning()) {
            $process->stop(static::STOP_TIMEOUT_SECONDS, SIGTERM);
        }

        $this->updateFinishedJobStatus($schedulerJobStatusTransfer, false, $throwable->getMessage(), new DateTimeImmutable());
        $this->jobStatusWriter->saveJobStatus($schedulerJobStatusTransfer);
        $this->resetOutput();
    }

    protected function appendOutput(string $buffer): void
    {
        $this->output[] = $buffer;
        $this->outputBytes += strlen($buffer);

        while ($this->outputBytes > static::MAX_OUTPUT_BYTES && isset($this->output[1])) {
            $this->outputBytes -= strlen((string)array_shift($this->output));
        }
    }

    protected function resetOutput(): void
    {
        $this->output = [];
        $this->outputBytes = 0;
    }

    protected function stopTimedOutProcess(Process $process, int $timeout): void
    {
        if (!$process->isRunning()) {
            return;
        }

        $process->stop(static::STOP_TIMEOUT_SECONDS, SIGTERM);
        $this->appendOutput(sprintf(static::TIMEOUT_MESSAGE_TEMPLATE, $timeout));
    }

    protected function createRunningJobStatusTransfer(
        CommandMessageInterface $commandMessage,
        DateTimeImmutable $startedAt
    ): SchedulerJobStatusTransfer {
        $now = $startedAt->format(DateTimeInterface::ATOM);

        return (new SchedulerJobStatusTransfer())
            ->setName($commandMessage->getName())
            ->setCommand($commandMessage->getCommand())
            ->setWorkerName($this->getWorkerName())
            ->setStatus(SymfonySchedulerConfig::STATUS_RUNNING)
            ->setStartedAt($now)
            ->setUpdatedAt($now);
    }

    protected function updateFinishedJobStatus(
        SchedulerJobStatusTransfer $schedulerJobStatusTransfer,
        bool $isSuccessful,
        ?string $result,
        DateTimeImmutable $finishedAt
    ): void {
        $now = $finishedAt->format(DateTimeInterface::ATOM);

        $schedulerJobStatusTransfer
            ->setStatus($isSuccessful ? SymfonySchedulerConfig::STATUS_SUCCESS : SymfonySchedulerConfig::STATUS_ERROR)
            ->setFinishedAt($now)
            ->setUpdatedAt($now)
            ->setErrorMessage($isSuccessful ? null : $result);
    }

    protected function logExecution(
        CommandMessageInterface $commandMessage,
        Process $process,
        DateTimeImmutable $startedAt,
        DateTimeImmutable $finishedAt,
        int $peakMemoryBytes
    ): void {
        $logLevel = $process->isSuccessful() ? Logger::INFO : Logger::ERROR;

        $this->getLogger()->log($logLevel, static::LOG_MESSAGE, [
            static::LOG_KEY_NAME => $commandMessage->getName(),
            static::LOG_KEY_COMMAND => $commandMessage->getCommand(),
            static::LOG_KEY_EXIT_CODE => $process->getExitCode(),
            static::LOG_KEY_STARTED_AT => $startedAt->format(DateTimeInterface::ATOM),
            static::LOG_KEY_FINISHED_AT => $finishedAt->format(DateTimeInterface::ATOM),
            static::LOG_KEY_PEAK_MEMORY_BYTES => $peakMemoryBytes,
            static::LOG_KEY_OUTPUT => implode(PHP_EOL, $this->output),
        ]);
    }

    /**
     * Reads the approximate peak resident set size (RSS) of the child process from the Linux
     * /proc filesystem. Returns 0 when the PID is unknown or /proc is unavailable (e.g. non-Linux),
     * so the measurement degrades gracefully rather than breaking execution.
     */
    protected function readProcessMemoryUsage(?int $pid): int
    {
        if ($pid === null) {
            return 0;
        }

        $statusFilePath = sprintf(static::PROC_STATUS_PATH_PATTERN, $pid);
        if (!is_readable($statusFilePath)) {
            return 0;
        }

        $processStatus = (string)file_get_contents($statusFilePath);
        if (preg_match(static::PROC_STATUS_RSS_PATTERN, $processStatus, $matches) !== 1) {
            return 0;
        }

        return (int)$matches[1] * static::BYTES_PER_KILOBYTE;
    }

    protected function getWorkerName(): string
    {
        return sprintf('%s:%d', gethostname() ?: 'unknown', getmypid() ?: 0);
    }

    /**
     * @return array<int, (callable(int): mixed)|int|string>
     */
    protected function installSignalHandlers(Process $process): array
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return [];
        }

        pcntl_async_signals(true);

        $previousHandlers = [];
        foreach (static::HANDLED_SIGNALS as $signal) {
            $previousHandlers[$signal] = pcntl_signal_get_handler($signal);
        }

        foreach (static::HANDLED_SIGNALS as $signal) {
            $previousHandler = $previousHandlers[$signal];
            pcntl_signal($signal, function (int $receivedSignal) use ($process, $previousHandler): void {
                if ($process->isRunning()) {
                    $process->stop(static::STOP_TIMEOUT_SECONDS, SIGTERM);
                }

                $this->acquiredLockRegistry->releaseAcquiredLocks();
                $this->forwardSignal($receivedSignal, $previousHandler);
            });
        }

        return $previousHandlers;
    }

    protected function forwardSignal(int $signal, callable|int|string $previousHandler): void
    {
        if (is_callable($previousHandler)) {
            $previousHandler($signal);

            return;
        }

        if (!is_int($previousHandler)) {
            return;
        }

        pcntl_signal($signal, $previousHandler);
        $this->raiseSignal($signal);
    }

    protected function raiseSignal(int $signal): void
    {
        if (!function_exists('posix_kill') || !function_exists('posix_getpid')) {
            return;
        }

        posix_kill(posix_getpid(), $signal);
    }

    /**
     * @param array<int, (callable(int): mixed)|int|string> $previousHandlers
     */
    protected function restoreSignalHandlers(array $previousHandlers): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        foreach ($previousHandlers as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
    }

    protected function prepareResult(bool $isSuccessful): ?string
    {
        if ($isSuccessful) {
            return null;
        }

        return implode(PHP_EOL, $this->output);
    }
}
