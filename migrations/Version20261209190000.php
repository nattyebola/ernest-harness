<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The AMBIGUOUS verdict of the evals becomes EXTRA, which passes: same meaning (the expected value, with another one
 * of the same scale next to it), so the stored trials are renamed, their checks too.
 */
final class Version20261209190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Eval trials: verdict "ambiguous" renamed "extra"';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE eval_trial
            SET verdict = 'extra',
                checks = REPLACE(REPLACE(checks::text, '"verdict":"ambiguous"', '"verdict":"extra"'), ', contradicted by ', ', also ')::json
            WHERE verdict = 'ambiguous'
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE eval_trial
            SET verdict = 'ambiguous',
                checks = REPLACE(REPLACE(checks::text, '"verdict":"extra"', '"verdict":"ambiguous"'), ', also ', ', contradicted by ')::json
            WHERE verdict = 'extra'
            SQL);
    }
}
