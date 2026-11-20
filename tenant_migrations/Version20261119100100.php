<?php

declare(strict_types=1);

namespace TenantMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/** Jetons à usage unique pour définir un mot de passe (invitation, puis mot de passe oublié). */
final class Version20261119100100 extends AbstractMigration
{
    /** MySQL valide chaque DDL implicitement : une transaction autour ne sert à rien et fait échouer le commit. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function getDescription(): string
    {
        return 'Tenant : jetons_mot_de_passe';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('jetons_mot_de_passe');
        $table->addOption('engine', 'InnoDB');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('utilisateur_id', Types::INTEGER);
        $table->addColumn('token_hash', Types::STRING, ['length' => 64]);
        $table->addColumn('type', Types::STRING, ['length' => 20]);
        $table->addColumn('expires_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('used_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['token_hash'], 'uniq_jetons_mot_de_passe_hash');
        $table->addForeignKeyConstraint('utilisateurs', ['utilisateur_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('jetons_mot_de_passe');
    }
}
