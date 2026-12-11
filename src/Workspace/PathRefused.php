<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Path refused by PathGuard. No dependency: the class is also loaded by the sandbox server.
 * The message is meant for the model: never an absolute path in it.
 */
final class PathRefused extends \RuntimeException
{
}
