<?php

declare(strict_types=1);

namespace App\User;

/**
 * Account deletion refused by a safeguard. The message is a translation key (messages domain).
 */
final class UserDeletionRefusedException extends \RuntimeException
{
    public const string SELF = 'admin.user.delete_self';
    public const string LAST_ADMIN = 'admin.user.delete_last_admin';
}
