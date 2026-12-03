<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add type to import_job';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE import_job ADD type VARCHAR(20) DEFAULT 'member' NOT NULL");
        $this->addSql('ALTER TABLE import_job ALTER type DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import_job DROP type');
    }
}
