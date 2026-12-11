<?php

declare(strict_types=1);

namespace App\Tests\Isolation;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Gives each test its own files in RAM (TestFiles): created before setUp(), deleted after tearDown().
 *
 * PHPUnit emits no "finished" event for a test skipped or failed in setUp(): its files are deleted when the next
 * test starts, or when the process ends.
 */
final class TestFilesExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers(
            new class implements PreparationStartedSubscriber {
                public function notify(PreparationStarted $event): void
                {
                    TestFiles::start();
                }
            },
            new class implements FinishedSubscriber {
                public function notify(Finished $event): void
                {
                    TestFiles::finish();
                }
            },
        );
        register_shutdown_function(TestFiles::finish(...));
    }
}
