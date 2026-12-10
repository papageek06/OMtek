<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Evite de rejouer une entree ou une sortie du stock general.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('general_stock_write_receipt');
        $table->addOption('engine', 'InnoDB');
        $table->addColumn('actor_id', Types::INTEGER);
        $table->addColumn('request_key', Types::STRING, ['length' => 36]);
        $table->addColumn('piece_id', Types::INTEGER);
        $table->addColumn('quantity_delta', Types::INTEGER);
        $table->addColumn('movement_id', Types::INTEGER);
        $table->setPrimaryKey(['actor_id', 'request_key']);
        $table->addForeignKeyConstraint('user', ['actor_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('general_stock_write_receipt');
    }
}
