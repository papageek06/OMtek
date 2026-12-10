<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Memorise les creations mobiles pour appliquer chaque saisie une seule fois.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('site_write_receipt');
        $table->addOption('engine', 'InnoDB');
        $table->addColumn('site_id', Types::INTEGER);
        $table->addColumn('actor_id', Types::INTEGER);
        $table->addColumn('operation', Types::STRING, ['length' => 24]);
        $table->addColumn('request_key', Types::STRING, ['length' => 36]);
        $table->addColumn('request_hash', Types::STRING, ['length' => 64]);
        $table->addColumn('resource_id', Types::INTEGER);
        $table->setPrimaryKey(['site_id', 'actor_id', 'operation', 'request_key']);
        $table->addForeignKeyConstraint('site', ['site_id'], ['id'], ['onDelete' => 'CASCADE']);
        $table->addForeignKeyConstraint('user', ['actor_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('site_write_receipt');
    }
}
