<?php

declare(strict_types=1);

namespace TenantMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/** Bulletins PDF archivés (anciens bulletins, autre système) rattachés à un élève. Le fichier est stocké hors base. */
final class Version20261122100100 extends AbstractMigration
{
    /** MySQL valide chaque DDL implicitement : une transaction autour ne sert à rien et fait échouer le commit. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function getDescription(): string
    {
        return 'Tenant : bulletins_archives';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('bulletins_archives');
        $table->addOption('engine', 'InnoDB');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('eleve_id', Types::INTEGER);
        $table->addColumn('annee', Types::STRING, ['length' => 20]);
        $table->addColumn('periode', Types::STRING, ['length' => 50]);
        $table->addColumn('classe', Types::STRING, ['length' => 100, 'notnull' => false]);
        $table->addColumn('fichier', Types::STRING, ['length' => 120]);
        $table->addColumn('nom_original', Types::STRING, ['length' => 150]);
        $table->addColumn('taille', Types::INTEGER);
        $table->addColumn('empreinte', Types::STRING, ['length' => 64]);
        $table->addColumn('depose_par', Types::STRING, ['length' => 180]);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['eleve_id', 'annee', 'periode'], 'uniq_bulletins_archives_eleve_periode');
        $table->addForeignKeyConstraint('eleves', ['eleve_id'], ['id'], ['onDelete' => 'RESTRICT']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('bulletins_archives');
    }
}
