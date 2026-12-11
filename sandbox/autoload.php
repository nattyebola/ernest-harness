<?php

declare(strict_types=1);

// Classes of the harness, mounted read-only under /srv/app (compose.yaml): only src/Sandbox/ and src/Workspace/.
// An autoloader rather than a list of requires: a class added to src/Sandbox/ and forgotten here was an HTTP 500.
// What these files may depend on (plain PHP, no Composer) is checked by SandboxClassesArePureTest.
spl_autoload_register(static function (string $class): void {
    if (1 !== preg_match('/^App\\\\((?:Sandbox|Workspace)\\\\[A-Za-z0-9_\\\\]+)$/', $class, $match)) {
        return;
    }
    $file = __DIR__.'/../app/'.str_replace('\\', '/', $match[1]).'.php';
    if (is_file($file)) {
        require $file;
    }
});
