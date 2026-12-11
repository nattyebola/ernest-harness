<?php

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude(['var', 'workspace'])
    ->notPath([
        'config/bundles.php',
        'config/reference.php',
    ])
;

return (new PhpCsFixer\Config())
    ->setRules([
        '@Symfony' => true,
    ])
    // PHP-CS-Fixer only knows the syntax up to PHP 8.5; the image runs 8.6.
    // Remove once an 8.6-compatible release is out (debt D0).
    ->setUnsupportedPhpVersionAllowed(true)
    // Two processes, like PHPStan and Rector: the php container is capped at 2 GB.
    ->setParallelConfig(new PhpCsFixer\Runner\Parallel\ParallelConfig(2))
    ->setFinder($finder)
;
