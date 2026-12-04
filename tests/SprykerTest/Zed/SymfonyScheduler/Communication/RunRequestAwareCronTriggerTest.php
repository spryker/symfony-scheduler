<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace SprykerTest\Zed\SymfonyScheduler\Communication;

use ArrayObject;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Spryker\Client\SymfonyScheduler\Cache\ScheduleStateCache;
use Spryker\Client\SymfonyScheduler\Reader\JobRunRequestReaderInterface;
use Spryker\Client\SymfonyScheduler\Redis\SymfonySchedulerRedisWrapperInterface;
use Spryker\Client\SymfonyScheduler\Trigger\RunRequestAwareCronTrigger;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

/**
 * Auto-generated group annotations
 *
 * @group SprykerTest
 * @group Zed
 * @group SymfonyScheduler
 * @group Communication
 * @group RunRequestAwareCronTriggerTest
 * Add your own group annotations below this line
 */
class RunRequestAwareCronTriggerTest extends Unit
{
    /**
     * @var string
     */
    protected const TEST_JOB_NAME = 'test-job';

    protected const string YEARLY_CRON_EXPRESSION = '0 0 1 1 *';

    protected const string STATE_KEY_PREFIX = 'scheduler:state:';

    protected const string CHECKPOINT_KEY_PREFIX = 'scheduler_checkpoint_';

    protected const int SECONDS_UNTIL_THE_START_RUN_IS_DUE = 2;

    public function testGetNextRunDateReturnsADateRightAfterRunWhenRunRequestIsConsumed(): void
    {
        // Arrange
        $run = new DateTimeImmutable('2026-07-21 10:00:00');

        $jobRunRequestReaderMock = $this->createMock(JobRunRequestReaderInterface::class);
        $jobRunRequestReaderMock
            ->expects($this->once())
            ->method('consumeRunRequest')
            ->with(static::TEST_JOB_NAME)
            ->willReturn(true);

        $innerTriggerMock = $this->createMock(TriggerInterface::class);
        $innerTriggerMock
            ->expects($this->never())
            ->method('getNextRunDate');

        $trigger = new RunRequestAwareCronTrigger($innerTriggerMock, $jobRunRequestReaderMock, static::TEST_JOB_NAME);

        // Act
        $nextRunDate = $trigger->getNextRunDate($run);

        // Assert
        $this->assertGreaterThan($run, $nextRunDate);
        $this->assertLessThanOrEqual($run->modify('+1 second'), $nextRunDate);
    }

    public function testGetNextRunDateDelegatesToInnerTriggerWhenNoRunRequestExists(): void
    {
        // Arrange
        $run = new DateTimeImmutable('2026-07-21 10:00:00');
        $nextCronRun = new DateTimeImmutable('2026-07-22 06:00:00');

        $jobRunRequestReaderMock = $this->createMock(JobRunRequestReaderInterface::class);
        $jobRunRequestReaderMock
            ->method('consumeRunRequest')
            ->willReturn(false);

        $innerTriggerMock = $this->createMock(TriggerInterface::class);
        $innerTriggerMock
            ->expects($this->once())
            ->method('getNextRunDate')
            ->with($run)
            ->willReturn($nextCronRun);

        $trigger = new RunRequestAwareCronTrigger($innerTriggerMock, $jobRunRequestReaderMock, static::TEST_JOB_NAME);

        // Act
        $nextRunDate = $trigger->getNextRunDate($run);

        // Assert
        $this->assertSame($nextCronRun, $nextRunDate);
    }

    public function testToStringDelegatesToInnerTriggerToKeepIdentityStable(): void
    {
        // Arrange
        $innerTriggerMock = $this->createMock(TriggerInterface::class);
        $innerTriggerMock
            ->method('__toString')
            ->willReturn('0 6 * * *');

        $trigger = new RunRequestAwareCronTrigger(
            $innerTriggerMock,
            $this->createMock(JobRunRequestReaderInterface::class),
            static::TEST_JOB_NAME,
        );

        // Act
        $triggerExpression = (string)$trigger;

        // Assert
        $this->assertSame('0 6 * * *', $triggerExpression);
    }

    public function testRunRequestFiresWhenTheScheduleHasACheckpoint(): void
    {
        // Arrange
        $runRequests = new ArrayObject();
        [$schedule, $messageGenerator] = $this->createStatefulGenerator($runRequests, false);
        $this->countDueMessages($messageGenerator);

        // Act
        $runRequests->offsetSet(static::TEST_JOB_NAME, true);
        $schedule->setRestart(true);
        $dueMessageCount = $this->countDueMessages($messageGenerator);

        // Assert
        $this->assertSame(1, $dueMessageCount);
    }

    public function testRunOnStartFiresOnceOnTheFirstPollOfAConsumerWithACheckpoint(): void
    {
        // Arrange
        [, $messageGenerator] = $this->createStatefulGenerator(new ArrayObject(), true);

        // Act
        $firstPollMessageCount = $this->countDueMessages($messageGenerator);
        $secondPollMessageCount = $this->countDueMessages($messageGenerator);

        // Assert
        $this->assertSame(1, $firstPollMessageCount);
        $this->assertSame(0, $secondPollMessageCount);
    }

    public function testRunOnStartFiresWithinASecondOfAConsumerWithoutACheckpoint(): void
    {
        // Arrange
        $clock = new MockClock();
        [, $messageGenerator] = $this->createStatefulGenerator(new ArrayObject(), true, false, $clock);
        $firstPollMessageCount = $this->countDueMessages($messageGenerator);

        // Act
        $clock->sleep(static::SECONDS_UNTIL_THE_START_RUN_IS_DUE);
        $dueMessageCount = $this->countDueMessages($messageGenerator);

        // Assert
        $this->assertSame(0, $firstPollMessageCount);
        $this->assertSame(1, $dueMessageCount);
    }

    /**
     * @param \ArrayObject<string, bool> $runRequests
     * @param bool $isRunOnStart
     * @param bool $hasCheckpoint
     * @param \Symfony\Component\Clock\MockClock $clock
     *
     * @return array{0: \Symfony\Component\Scheduler\Schedule, 1: \Symfony\Component\Scheduler\Generator\MessageGenerator}
     */
    protected function createStatefulGenerator(
        ArrayObject $runRequests,
        bool $isRunOnStart,
        bool $hasCheckpoint = true,
        MockClock $clock = new MockClock()
    ): array {
        $jobRunRequestReaderMock = $this->createMock(JobRunRequestReaderInterface::class);
        $jobRunRequestReaderMock
            ->method('consumeRunRequest')
            ->willReturnCallback(function (string $name) use ($runRequests): bool {
                $isRequested = $runRequests[$name] ?? false;
                unset($runRequests[$name]);

                return $isRequested;
            });

        $message = new stdClass();
        $trigger = new RunRequestAwareCronTrigger(
            RecurringMessage::cron(static::YEARLY_CRON_EXPRESSION, $message)->getTrigger(),
            $jobRunRequestReaderMock,
            static::TEST_JOB_NAME,
            $isRunOnStart,
        );

        $scheduleStateCache = new ScheduleStateCache($this->createInMemoryRedisWrapper(), static::STATE_KEY_PREFIX);
        if ($hasCheckpoint) {
            $lastRunTime = $clock->now()->modify('-10 seconds');
            $scheduleStateCache->get(static::CHECKPOINT_KEY_PREFIX . static::TEST_JOB_NAME, fn (): array => [$lastRunTime, 0, $lastRunTime]);
        }

        $schedule = (new Schedule())
            ->add(RecurringMessage::trigger($trigger, $message))
            ->processOnlyLastMissedRun(true)
            ->stateful($scheduleStateCache);

        return [$schedule, new MessageGenerator($schedule, static::TEST_JOB_NAME, $clock)];
    }

    protected function createInMemoryRedisWrapper(): SymfonySchedulerRedisWrapperInterface
    {
        $storage = new ArrayObject();

        $redisWrapperMock = $this->createMock(SymfonySchedulerRedisWrapperInterface::class);
        $redisWrapperMock
            ->method('set')
            ->willReturnCallback(function (string $key, string $value) use ($storage): bool {
                $storage[$key] = $value;

                return true;
            });
        $redisWrapperMock
            ->method('getMulti')
            ->willReturnCallback(fn (array $keys): array => array_intersect_key($storage->getArrayCopy(), array_flip($keys)));

        return $redisWrapperMock;
    }

    protected function countDueMessages(MessageGenerator $messageGenerator): int
    {
        return iterator_count($messageGenerator->getMessages());
    }
}
