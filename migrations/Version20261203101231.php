<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261203101231 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE agency_payment ADD code VARCHAR(30) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_1B281D5C77153098 ON agency_payment (code)');
        $this->addSql('ALTER TABLE cash_session ADD code VARCHAR(30) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8EA8C78877153098 ON cash_session (code)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX UNIQ_1B281D5C77153098');
        $this->addSql('ALTER TABLE agency_payment DROP code');
        $this->addSql('DROP INDEX UNIQ_8EA8C78877153098');
        $this->addSql('ALTER TABLE cash_session DROP code');
    }
}
