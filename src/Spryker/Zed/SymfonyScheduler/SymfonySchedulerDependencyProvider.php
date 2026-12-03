<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace Spryker\Zed\SymfonyScheduler;

use Spryker\Zed\Kernel\AbstractBundleDependencyProvider;
use Spryker\Zed\Kernel\Container;

class SymfonySchedulerDependencyProvider extends AbstractBundleDependencyProvider
{
    public const string PLUGINS_SCHEDULER_HANDLER_PROVIDER = 'PLUGINS_SCHEDULER_HANDLER_PROVIDER';

    public const string CLIENT_SYMFONY_SCHEDULER = 'CLIENT_SYMFONY_SCHEDULER';

    public function provideBusinessLayerDependencies(Container $container): Container
    {
        $container = parent::provideBusinessLayerDependencies($container);
        $container = $this->addSchedulerHandlerProviderPlugins($container);
        $container = $this->addSymfonySchedulerClient($container);

        return $container;
    }

    public function provideCommunicationLayerDependencies(Container $container): Container
    {
        $container = parent::provideCommunicationLayerDependencies($container);
        $container = $this->addSymfonySchedulerClient($container);

        return $container;
    }

    protected function addSchedulerHandlerProviderPlugins(Container $container): Container
    {
        $container->set(static::PLUGINS_SCHEDULER_HANDLER_PROVIDER, function () {
            return $this->getSchedulerHandlerProviderPlugins();
        });

        return $container;
    }

    /**
     * @api
     *
     * @return array<\Spryker\Shared\SymfonySchedulerExtension\Dependency\Plugin\SchedulerHandlerProviderPluginInterface>
     */
    protected function getSchedulerHandlerProviderPlugins(): array
    {
        return [];
    }

    protected function addSymfonySchedulerClient(Container $container): Container
    {
        $container->set(static::CLIENT_SYMFONY_SCHEDULER, function (Container $container) {
            return $container->getLocator()->symfonyScheduler()->client();
        });

        return $container;
    }
}
