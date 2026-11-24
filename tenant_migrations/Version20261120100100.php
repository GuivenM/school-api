<?php

declare(strict_types=1);

namespace TenantMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/** Frais de scolarité, remises (bourses, réductions) et paiements (reçus numérotés). Montants en francs CFA entiers. */
final class Version20261120100100 extends AbstractMigration
{
    /** MySQL valide chaque DDL implicitement : une transaction autour ne sert à rien et fait échouer le commit. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function getDescription(): string
    {
        return 'Tenant : frais, remises, paiements';
    }

    public function up(Schema $schema): void
    {
        $frais = $schema->createTable('frais');
        $frais->addOption('engine', 'InnoDB');
        $frais->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $frais->addColumn('annee_id', Types::INTEGER);
        $frais->addColumn('niveau_id', Types::INTEGER, ['notnull' => false]);
        $frais->addColumn('libelle', Types::STRING, ['length' => 100]);
        $frais->addColumn('montant', Types::INTEGER);
        $frais->addColumn('echeance', Types::DATE_IMMUTABLE, ['notnull' => false]);
        $frais->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $frais->setPrimaryKey(['id']);
        $frais->addForeignKeyConstraint('annees_scolaires', ['annee_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $frais->addForeignKeyConstraint('niveaux', ['niveau_id'], ['id'], ['onDelete' => 'RESTRICT']);

        $remises = $schema->createTable('remises');
        $remises->addOption('engine', 'InnoDB');
        $remises->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $remises->addColumn('inscription_id', Types::INTEGER);
        $remises->addColumn('frais_id', Types::INTEGER);
        $remises->addColumn('montant', Types::INTEGER);
        $remises->addColumn('motif', Types::STRING, ['length' => 255]);
        $remises->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $remises->setPrimaryKey(['id']);
        $remises->addUniqueIndex(['inscription_id', 'frais_id'], 'uniq_remises_inscription_frais');
        $remises->addForeignKeyConstraint('inscriptions', ['inscription_id'], ['id'], ['onDelete' => 'CASCADE']);
        $remises->addForeignKeyConstraint('frais', ['frais_id'], ['id'], ['onDelete' => 'RESTRICT']);

        $paiements = $schema->createTable('paiements');
        $paiements->addOption('engine', 'InnoDB');
        $paiements->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $paiements->addColumn('numero', Types::STRING, ['length' => 20]);
        $paiements->addColumn('inscription_id', Types::INTEGER);
        $paiements->addColumn('frais_id', Types::INTEGER);
        $paiements->addColumn('montant', Types::INTEGER);
        $paiements->addColumn('mode', Types::STRING, ['length' => 20]);
        $paiements->addColumn('reference', Types::STRING, ['length' => 100, 'notnull' => false]);
        $paiements->addColumn('verseur', Types::STRING, ['length' => 150, 'notnull' => false]);
        $paiements->addColumn('date_paiement', Types::DATE_IMMUTABLE);
        $paiements->addColumn('statut', Types::STRING, ['length' => 20]);
        $paiements->addColumn('motif_annulation', Types::STRING, ['length' => 255, 'notnull' => false]);
        $paiements->addColumn('annule_le', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $paiements->addColumn('annule_par', Types::STRING, ['length' => 180, 'notnull' => false]);
        $paiements->addColumn('encaisse_par', Types::STRING, ['length' => 180]);
        $paiements->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $paiements->setPrimaryKey(['id']);
        $paiements->addUniqueIndex(['numero'], 'uniq_paiements_numero');
        $paiements->addIndex(['statut'], 'idx_paiements_statut');
        $paiements->addForeignKeyConstraint('inscriptions', ['inscription_id'], ['id'], ['onDelete' => 'RESTRICT']);
        $paiements->addForeignKeyConstraint('frais', ['frais_id'], ['id'], ['onDelete' => 'RESTRICT']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('paiements');
        $schema->dropTable('remises');
        $schema->dropTable('frais');
    }
}
