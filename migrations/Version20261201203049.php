<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Deleting a user keeps their blog comments (#1676): the author and the blame columns of post_comment become NULL, and
 * the page shows "deleted user". Before, the foreign keys had no delete rule and the deletion failed.
 */
final class Version20261201203049 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep blog comments of deleted users: set their user references to NULL on delete.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE post_comment DROP CONSTRAINT FK_A99CE55FF675F31B');
        $this->addSql('ALTER TABLE post_comment DROP CONSTRAINT FK_A99CE55FB03A8386');
        $this->addSql('ALTER TABLE post_comment DROP CONSTRAINT FK_A99CE55F896DBBDE');
        $this->addSql('ALTER TABLE post_comment ALTER author_id DROP NOT NULL');
        $this->addSql('ALTER TABLE post_comment ALTER created_by_id DROP NOT NULL');
        $this->addSql('ALTER TABLE post_comment ADD CONSTRAINT FK_A99CE55FF675F31B FOREIGN KEY (author_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE post_comment ADD CONSTRAINT FK_A99CE55FB03A8386 FOREIGN KEY (created_by_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE post_comment ADD CONSTRAINT FK_A99CE55F896DBBDE FOREIGN KEY (updated_by_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    /**
     * Fails while comments of deleted users exist, because their author is NULL.
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE post_comment DROP CONSTRAINT FK_A99CE55FF675F31B');
        $this->addSql('ALTER TABLE post_comment DROP CONSTRAINT FK_A99CE55FB03A8386');
        $this->addSql('ALTER TABLE post_comment DROP CONSTRAINT FK_A99CE55F896DBBDE');
        $this->addSql('ALTER TABLE post_comment ALTER author_id SET NOT NULL');
        $this->addSql('ALTER TABLE post_comment ALTER created_by_id SET NOT NULL');
        $this->addSql('ALTER TABLE post_comment ADD CONSTRAINT FK_A99CE55FF675F31B FOREIGN KEY (author_id) REFERENCES "user" (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE post_comment ADD CONSTRAINT FK_A99CE55FB03A8386 FOREIGN KEY (created_by_id) REFERENCES "user" (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE post_comment ADD CONSTRAINT FK_A99CE55F896DBBDE FOREIGN KEY (updated_by_id) REFERENCES "user" (id) NOT DEFERRABLE');
    }
}
