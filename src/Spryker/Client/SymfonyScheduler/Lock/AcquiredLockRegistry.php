<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace Spryker\Client\SymfonyScheduler\Lock;

use Spryker\Shared\Log\LoggerTrait;
use Symfony\Component\Lock\LockInterface;
use Throwable;

class AcquiredLockRegistry implements AcquiredLockRegistryInterface
{
    use LoggerTrait;

    protected const string LOG_MESSAGE_REFRESH_FAILED = 'Scheduler lock could not be refreshed; another worker can take it over when it expires.';

    protected const string LOG_MESSAGE_RELEASE_FAILED = 'Scheduler lock could not be released; it will expire on its own.';

    protected const string LOG_KEY_EXCEPTION = 'exception';

    /**
     * @var array<int, \Symfony\Component\Lock\LockInterface>
     */
    protected array $locks = [];

    public function register(LockInterface $lock): void
    {
        $this->locks[spl_object_id($lock)] = $lock;
    }

    public function unregister(LockInterface $lock): void
    {
        unset($this->locks[spl_object_id($lock)]);
    }

    public function refreshAcquiredLocks(): void
    {
        foreach ($this->locks as $lock) {
            try {
                if ($lock->isAcquired()) {
                    $lock->refresh();
                }
            } catch (Throwable $throwable) {
                $this->getLogger()->warning(static::LOG_MESSAGE_REFRESH_FAILED, [static::LOG_KEY_EXCEPTION => $throwable]);
            }
        }
    }

    public function releaseAcquiredLocks(): void
    {
        foreach ($this->locks as $lock) {
            try {
                if ($lock->isAcquired()) {
                    $lock->release();
                }
            } catch (Throwable $throwable) {
                $this->getLogger()->warning(static::LOG_MESSAGE_RELEASE_FAILED, [static::LOG_KEY_EXCEPTION => $throwable]);
            }
        }

        $this->locks = [];
    }
}
