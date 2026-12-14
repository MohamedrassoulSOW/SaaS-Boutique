<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Colonnes identité plateforme absentes du schéma initial (name, representative).
 * Sans elles, /admin/fiscalite interroge une colonne inexistante.
 */
final class Version20261214143500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute le nom et le représentant sur les paramètres fiscaux plateforme';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE platform_fiscal_settings ADD name VARCHAR(120) DEFAULT 'NdamStore' NOT NULL, ADD representative VARCHAR(120) DEFAULT NULL");
        $this->addSql('ALTER TABLE platform_fiscal_settings ALTER name DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE platform_fiscal_settings DROP name, DROP representative');
    }
}
