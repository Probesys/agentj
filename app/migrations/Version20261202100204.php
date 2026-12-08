<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202100204 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add RedirectRule entity';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<SQL
            CREATE TABLE redirect_rule (
                id INT AUTO_INCREMENT NOT NULL,
                matching_pattern VARCHAR(255) NOT NULL,
                decision ENUM('allow', 'warn', 'block') NOT NULL,
                created DATETIME NOT NULL,
                updated DATETIME NOT NULL,
                PRIMARY KEY (id)
            )
            DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE redirect_rule');
    }
}
