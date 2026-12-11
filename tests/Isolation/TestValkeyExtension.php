<?php

declare(strict_types=1);

namespace App\Tests\Isolation;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Empties the process's Valkey database before each test (TestValkey): what a test left there, even after a failure,
 * never reaches the next one.
 */
final class TestValkeyExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(
            new class implements PreparationStartedSubscriber {
                public function notify(PreparationStarted $event): void
                {
                    TestValkey::empty();
                }
            },
        );
    }
}
