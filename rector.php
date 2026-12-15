<?php

declare(strict_types=1);

use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src', __DIR__.'/tests', __DIR__.'/sandbox', __DIR__.'/evals', __DIR__.'/migrations'])
    // PHP modernisation rules derived from the "php" constraint in composer.json.
    ->withPhpSets()
    // Symfony/PHPUnit rules matching the installed versions (read from composer.lock).
    ->withComposerBased(symfony: true, phpunit: true)
    ->withSymfonyContainerXml(__DIR__.'/var/cache/dev/App_KernelDevDebugContainer.xml')
    ->withAttributesSets()
    ->withPreparedSets(deadCode: true, codeQuality: true, typeDeclarations: true)
    // The php container is capped at 2 GB: without a cap, Rector starts up to 32 workers and gets killed
    // when its cache is cold. A worker's memory grows until it is replaced, after 8 jobs: with jobs of 16 files (the
    // default), two workers reach 1.6 GB and one gets killed ("Some parallel jobs have not finished"); of 4, 1 GB.
    ->withParallel(timeoutSeconds: 120, maxNumberOfProcess: 2, jobSize: 4)
    // Cache in var/ (mounted from the host), not the container's /tmp: it survives a recreated container.
    ->withCache(__DIR__.'/var/cache/rector', FileCacheStorage::class)
;
