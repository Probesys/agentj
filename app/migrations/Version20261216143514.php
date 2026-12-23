<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216143514 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create protected_link_visit to track visits on ProtectedLinks';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<SQL
            CREATE TABLE protected_link_visit (
                id INT AUTO_INCREMENT NOT NULL,
                created_at DATETIME NOT NULL,
                decision ENUM('block', 'warn', 'allow') NOT NULL,
                protected_link_id INT NOT NULL,
                INDEX IDX_F57C6BEA988CC6A9 (protected_link_id),
                PRIMARY KEY (id)
            )
            DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`
        SQL);
        $this->addSql(<<<SQL
            ALTER TABLE protected_link_visit
            ADD CONSTRAINT FK_F57C6BEA988CC6A9
            FOREIGN KEY (protected_link_id)
            REFERENCES protected_link (id)
            ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE protected_link_visit DROP FOREIGN KEY FK_F57C6BEA988CC6A9');
        $this->addSql('DROP TABLE protected_link_visit');
    }
}
