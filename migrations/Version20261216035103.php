<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216035103 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // 1. Ajout temporaire en nullable
        $this->addSql('ALTER TABLE agency ADD city_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE branch ADD city_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE platform_branch ADD city_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE route_stop ADD city_id INT DEFAULT NULL');

        // 2. Correspondance automatique des données existantes vers la table city
        $this->addSql("UPDATE agency a SET city_id = COALESCE((SELECT c.id FROM city c WHERE c.normalized_name = LOWER(TRIM(a.city)) AND c.country_code = UPPER(TRIM(a.country)) LIMIT 1), (SELECT c.id FROM city c WHERE c.normalized_name = LOWER(TRIM(a.city)) LIMIT 1), (SELECT id FROM city WHERE country_code = 'CD' ORDER BY id ASC LIMIT 1))");
        $this->addSql("UPDATE branch b SET city_id = COALESCE((SELECT c.id FROM city c WHERE c.normalized_name = LOWER(TRIM(b.city)) AND c.country_code = UPPER(TRIM(b.country)) LIMIT 1), (SELECT c.id FROM city c WHERE c.normalized_name = LOWER(TRIM(b.city)) LIMIT 1), (SELECT id FROM city WHERE country_code = 'CD' ORDER BY id ASC LIMIT 1))");
        $this->addSql("UPDATE platform_branch pb SET city_id = COALESCE((SELECT c.id FROM city c WHERE c.normalized_name = LOWER(TRIM(pb.city)) AND c.country_code = 'CD' LIMIT 1), (SELECT c.id FROM city c WHERE c.normalized_name = LOWER(TRIM(pb.city)) LIMIT 1), (SELECT id FROM city WHERE country_code = 'CD' ORDER BY id ASC LIMIT 1))");
        $this->addSql("UPDATE route_stop rs SET city_id = COALESCE((SELECT c.id FROM city c WHERE c.normalized_name = LOWER(TRIM(rs.city)) AND c.country_code = UPPER(TRIM(rs.country)) LIMIT 1), (SELECT c.id FROM city c WHERE c.normalized_name = LOWER(TRIM(rs.city)) LIMIT 1), (SELECT id FROM city WHERE country_code = 'CD' ORDER BY id ASC LIMIT 1))");

        // 3. Passage en NOT NULL, clés étrangères et suppression des anciennes colonnes texte
        $this->addSql('ALTER TABLE agency ALTER COLUMN city_id SET NOT NULL');
        $this->addSql('ALTER TABLE agency DROP country');
        $this->addSql('ALTER TABLE agency DROP city');
        $this->addSql('ALTER TABLE agency ADD CONSTRAINT FK_70C0C6E68BAC62AF FOREIGN KEY (city_id) REFERENCES city (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_70C0C6E68BAC62AF ON agency (city_id)');

        $this->addSql('ALTER TABLE branch ALTER COLUMN city_id SET NOT NULL');
        $this->addSql('ALTER TABLE branch DROP city');
        $this->addSql('ALTER TABLE branch DROP country');
        $this->addSql('ALTER TABLE branch ADD CONSTRAINT FK_BB861B1F8BAC62AF FOREIGN KEY (city_id) REFERENCES city (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_BB861B1F8BAC62AF ON branch (city_id)');

        $this->addSql('ALTER TABLE platform_branch ALTER COLUMN city_id SET NOT NULL');
        $this->addSql('ALTER TABLE platform_branch DROP city');
        $this->addSql('ALTER TABLE platform_branch ADD CONSTRAINT FK_516100428BAC62AF FOREIGN KEY (city_id) REFERENCES city (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_516100428BAC62AF ON platform_branch (city_id)');

        $this->addSql('ALTER TABLE route_stop ALTER COLUMN city_id SET NOT NULL');
        $this->addSql('ALTER TABLE route_stop DROP city');
        $this->addSql('ALTER TABLE route_stop DROP country');
        $this->addSql('ALTER TABLE route_stop ADD CONSTRAINT FK_141317338BAC62AF FOREIGN KEY (city_id) REFERENCES city (id) ON DELETE RESTRICT NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_141317338BAC62AF ON route_stop (city_id)');
    }


    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE agency DROP CONSTRAINT FK_70C0C6E68BAC62AF');
        $this->addSql('DROP INDEX IDX_70C0C6E68BAC62AF');
        $this->addSql('ALTER TABLE agency ADD country VARCHAR(100) NOT NULL');
        $this->addSql('ALTER TABLE agency ADD city VARCHAR(100) NOT NULL');
        $this->addSql('ALTER TABLE agency DROP city_id');
        $this->addSql('ALTER TABLE branch DROP CONSTRAINT FK_BB861B1F8BAC62AF');
        $this->addSql('DROP INDEX IDX_BB861B1F8BAC62AF');
        $this->addSql('ALTER TABLE branch ADD city VARCHAR(100) NOT NULL');
        $this->addSql('ALTER TABLE branch ADD country VARCHAR(100) NOT NULL');
        $this->addSql('ALTER TABLE branch DROP city_id');
        $this->addSql('ALTER TABLE platform_branch DROP CONSTRAINT FK_516100428BAC62AF');
        $this->addSql('DROP INDEX IDX_516100428BAC62AF');
        $this->addSql('ALTER TABLE platform_branch ADD city VARCHAR(100) NOT NULL');
        $this->addSql('ALTER TABLE platform_branch DROP city_id');
        $this->addSql('ALTER TABLE route_stop DROP CONSTRAINT FK_141317338BAC62AF');
        $this->addSql('DROP INDEX IDX_141317338BAC62AF');
        $this->addSql('ALTER TABLE route_stop ADD city VARCHAR(100) NOT NULL');
        $this->addSql('ALTER TABLE route_stop ADD country VARCHAR(100) NOT NULL');
        $this->addSql('ALTER TABLE route_stop DROP city_id');
    }
}
