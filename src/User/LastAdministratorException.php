<?php

declare(strict_types=1);

namespace App\User;

/**
 * Saving the account would leave the harness without any administrator: another one lost the role, or was deleted,
 * between the form's check and this write. The message is a translation key (validators domain, like the form's).
 */
final class LastAdministratorException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('user.admin.last_admin');
    }
}
