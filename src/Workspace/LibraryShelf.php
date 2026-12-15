<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Sandbox\Jail;

/**
 * Where a reference document comes from: shipped with Ernest (library/ in the repository, never changed from the site)
 * or added by the admins (workspace/_library/).
 */
enum LibraryShelf: string
{
    case Ernest = 'ernest';
    case Admin = 'admin';

    /**
     * The shelf's folder as the model sees it.
     */
    public function jailPath(): string
    {
        return match ($this) {
            self::Ernest => Jail::LIBRARY_ERNEST,
            self::Admin => Jail::LIBRARY_ADMIN,
        };
    }
}
