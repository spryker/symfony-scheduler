<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace Spryker\Client\SymfonyScheduler\Lock;

use Symfony\Component\Lock\LockInterface;

interface AcquiredLockRegistryInterface
{
    public function register(LockInterface $lock): void;

    public function unregister(LockInterface $lock): void;

    public function refreshAcquiredLocks(): void;

    public function releaseAcquiredLocks(): void;
}
