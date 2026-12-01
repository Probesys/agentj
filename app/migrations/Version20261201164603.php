<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201164603 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the protected_link table to store the protected links of rewritten URLs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<SQL
            CREATE TABLE protected_link (
                id INT AUTO_INCREMENT NOT NULL,
                token VARBINARY(22) NOT NULL,
                destination LONGTEXT NOT NULL,
                recipient VARCHAR(255) NOT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE INDEX UNIQ_683B0C835F37A13B (token),
                INDEX protected_link_idx_recipient (recipient),
                INDEX protected_link_idx_created_at (created_at),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE protected_link');
    }
}
