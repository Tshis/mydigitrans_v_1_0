<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216041205 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE city ADD created_by_id INT DEFAULT NULL');
        $this->addSql("UPDATE city SET created_by_id = COALESCE((SELECT id FROM \"user\" WHERE email = 'system@mydigitrans.cd' LIMIT 1), (SELECT id FROM \"user\" WHERE user_type = 'platform' ORDER BY id ASC LIMIT 1))");
        $this->addSql('ALTER TABLE city ALTER COLUMN created_by_id SET NOT NULL');
        $this->addSql('ALTER TABLE city ADD CONSTRAINT FK_2D5B0234B03A8386 FOREIGN KEY (created_by_id) REFERENCES "user" (id) NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_2D5B0234B03A8386 ON city (created_by_id)');
    }


    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE city DROP CONSTRAINT FK_2D5B0234B03A8386');
        $this->addSql('DROP INDEX IDX_2D5B0234B03A8386');
        $this->addSql('ALTER TABLE city DROP created_by_id');
    }
}
