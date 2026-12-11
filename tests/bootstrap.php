<?php

declare(strict_types=1);

use App\Tests\Isolation\TestDatabase;
use Symfony\Component\Dotenv\Dotenv;

require __DIR__.'/../vendor/autoload.php';

new Dotenv()->bootEnv(__DIR__.'/../.env');

// This process's PostgreSQL database (TestDatabase): built here, before the first test, if migrations changed.
TestDatabase::prepare();

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}
