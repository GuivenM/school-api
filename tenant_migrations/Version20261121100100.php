<?php

declare(strict_types=1);

namespace TenantMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/** Journal d'audit : qui a fait quoi, quand, avec quels changements. */
final class Version20261121100100 extends AbstractMigration
{
    /** MySQL valide chaque DDL implicitement : une transaction autour ne sert à rien et fait échouer le commit. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function getDescription(): string
    {
        return 'Tenant : journal_audit';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('journal_audit');
        $table->addOption('engine', 'InnoDB');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('occurred_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('acteur_id', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('acteur_email', Types::STRING, ['length' => 180, 'notnull' => false]);
        $table->addColumn('evenement', Types::STRING, ['length' => 20]);
        $table->addColumn('entite', Types::STRING, ['length' => 60, 'notnull' => false]);
        $table->addColumn('entite_id', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('changements', Types::JSON, ['notnull' => false]);
        $table->addColumn('ip', Types::STRING, ['length' => 45, 'notnull' => false]);
        $table->addColumn('requete', Types::STRING, ['length' => 150]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['entite', 'entite_id'], 'idx_journal_entite');
        $table->addIndex(['acteur_id'], 'idx_journal_acteur');
        $table->addIndex(['occurred_at'], 'idx_journal_date');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('journal_audit');
    }
}
