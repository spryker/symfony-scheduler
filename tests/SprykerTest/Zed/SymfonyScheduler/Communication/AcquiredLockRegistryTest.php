<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace SprykerTest\Zed\SymfonyScheduler\Communication;

use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use Spryker\Client\SymfonyScheduler\Lock\AcquiredLockRegistry;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockInterface;

/**
 * Auto-generated group annotations
 *
 * @group SprykerTest
 * @group Zed
 * @group SymfonyScheduler
 * @group Communication
 * @group AcquiredLockRegistryTest
 * Add your own group annotations below this line
 */
class AcquiredLockRegistryTest extends Unit
{
    public function testRefreshesOnlyTheLocksThisProcessHoldsAndSurvivesALostLock(): void
    {
        // Arrange
        $lostLockMock = $this->createLockMock(true);
        $lostLockMock->method('refresh')->willThrowException(new LockConflictedException());
        $heldLockMock = $this->createLockMock(true);
        $heldLockMock->expects($this->once())->method('refresh');
        $foreignLockMock = $this->createLockMock(false);
        $foreignLockMock->expects($this->never())->method('refresh');
        $unregisteredLockMock = $this->createLockMock(true);
        $unregisteredLockMock->expects($this->never())->method('refresh');

        $acquiredLockRegistry = $this->createAcquiredLockRegistry([$lostLockMock, $heldLockMock, $foreignLockMock, $unregisteredLockMock]);
        $acquiredLockRegistry->unregister($unregisteredLockMock);

        // Act
        $acquiredLockRegistry->refreshAcquiredLocks();
    }

    public function testReleasesEveryHeldLockAndSurvivesALockThatCannotBeReleased(): void
    {
        // Arrange
        $failingLockMock = $this->createLockMock(true);
        $failingLockMock->method('release')->willThrowException(new LockReleasingException());
        $heldLockMock = $this->createLockMock(true);
        $heldLockMock->expects($this->once())->method('release');
        $foreignLockMock = $this->createLockMock(false);
        $foreignLockMock->expects($this->never())->method('release');

        $acquiredLockRegistry = $this->createAcquiredLockRegistry([$failingLockMock, $heldLockMock, $foreignLockMock]);

        // Act
        $acquiredLockRegistry->releaseAcquiredLocks();
    }

    public function testSurvivesALockStoreErrorThatIsNotALockException(): void
    {
        // Arrange
        $brokenLockMock = $this->createLockMock(true);
        $brokenLockMock->method('refresh')->willThrowException(new RuntimeException('redis connection lost'));
        $heldLockMock = $this->createLockMock(true);
        $heldLockMock->expects($this->once())->method('refresh');
        $acquiredLockRegistry = $this->createAcquiredLockRegistry([$brokenLockMock, $heldLockMock]);

        // Act
        $acquiredLockRegistry->refreshAcquiredLocks();
    }

    public function testDoesNotRefreshALockAfterItWasReleased(): void
    {
        // Arrange
        $lockMock = $this->createLockMock(true);
        $lockMock->expects($this->never())->method('refresh');
        $acquiredLockRegistry = $this->createAcquiredLockRegistry([$lockMock]);
        $acquiredLockRegistry->releaseAcquiredLocks();

        // Act
        $acquiredLockRegistry->refreshAcquiredLocks();
    }

    /**
     * @param array<\Symfony\Component\Lock\LockInterface> $locks
     */
    protected function createAcquiredLockRegistry(array $locks): AcquiredLockRegistry
    {
        $acquiredLockRegistry = new AcquiredLockRegistry();

        foreach ($locks as $lock) {
            $acquiredLockRegistry->register($lock);
        }

        return $acquiredLockRegistry;
    }

    protected function createLockMock(bool $isAcquired): LockInterface|MockObject
    {
        $lockMock = $this->createMock(LockInterface::class);
        $lockMock->method('isAcquired')->willReturn($isAcquired);

        return $lockMock;
    }
}
