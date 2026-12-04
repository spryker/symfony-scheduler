<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace SprykerTest\Zed\SymfonyScheduler\Communication;

use Codeception\Test\Unit;
use Spryker\Client\Lock\LockClientInterface;
use Spryker\Client\SymfonyScheduler\Lock\AcquiredLockRegistryInterface;
use Spryker\Client\SymfonyScheduler\Lock\ScheduleLockProvider;
use Spryker\Client\SymfonyScheduler\SymfonySchedulerConfig;
use Symfony\Component\Lock\LockInterface;

/**
 * Auto-generated group annotations
 *
 * @group SprykerTest
 * @group Zed
 * @group SymfonyScheduler
 * @group Communication
 * @group ScheduleLockProviderTest
 * Add your own group annotations below this line
 */
class ScheduleLockProviderTest extends Unit
{
    protected const string TEST_JOB_NAME = 'check-product-validity';

    public function testCreateScheduleLockRegistersTheLockSoARunningJobRefreshesIt(): void
    {
        // Arrange
        $acquiredLockRegistryMock = $this->createMock(AcquiredLockRegistryInterface::class);
        $acquiredLockRegistryMock->expects($this->once())->method('register')->with($this->isInstanceOf(LockInterface::class));
        $scheduleLockProvider = $this->createScheduleLockProvider($acquiredLockRegistryMock);

        // Act
        $scheduleLockProvider->createScheduleLock(static::TEST_JOB_NAME);
    }

    public function testCreateScheduleLockRegistersTheSameLockItReturns(): void
    {
        // Arrange
        $registeredLocks = [];
        $acquiredLockRegistryMock = $this->createMock(AcquiredLockRegistryInterface::class);
        $acquiredLockRegistryMock->method('register')->willReturnCallback(function (LockInterface $lock) use (&$registeredLocks): void {
            $registeredLocks[] = $lock;
        });

        // Act
        $lock = $this->createScheduleLockProvider($acquiredLockRegistryMock)->createScheduleLock(static::TEST_JOB_NAME);

        // Assert
        $this->assertSame([$lock], $registeredLocks);
    }

    protected function createScheduleLockProvider(AcquiredLockRegistryInterface $acquiredLockRegistry): ScheduleLockProvider
    {
        $lockClientMock = $this->createMock(LockClientInterface::class);
        $lockClientMock->method('createLock')->willReturn($this->createMock(LockInterface::class));

        return new ScheduleLockProvider($lockClientMock, new SymfonySchedulerConfig(), $acquiredLockRegistry);
    }
}
