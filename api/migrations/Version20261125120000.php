<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les paramètres e-mail et les PDF des opérations.';
    }

    public function up(Schema $schema): void
    {
        $settings = $schema->createTable('operation_notification_settings');
        $settings->addOption('engine', 'InnoDB');
        $settings->addColumn('id', Types::INTEGER);
        $settings->addColumn('recipient', Types::STRING, ['length' => 254]);
        $settings->addColumn('cc', Types::JSON);
        $settings->setPrimaryKey(['id']);

        $notices = $schema->createTable('operation_notification');
        $notices->addOption('engine', 'InnoDB');
        $notices->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $notices->addColumn('site_id', Types::INTEGER);
        $notices->addColumn('intervention_id', Types::INTEGER, ['notnull' => false]);
        $notices->addColumn('type', Types::STRING, ['length' => 20]);
        $notices->addColumn('operation_key', Types::STRING, ['length' => 96]);
        $notices->addColumn('subject', Types::STRING, ['length' => 255]);
        $notices->addColumn('body', Types::TEXT);
        $notices->addColumn('pdf', Types::BLOB);
        $notices->addColumn('status', Types::STRING, ['length' => 24]);
        $notices->addColumn('attempts', Types::INTEGER);
        $notices->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $notices->addColumn('last_attempt_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $notices->setPrimaryKey(['id']);
        $notices->addUniqueIndex(['operation_key'], 'uniq_operation_notification_key');
        $notices->addIndex(['site_id', 'id'], 'idx_operation_notification_site');
        $notices->addIndex(['intervention_id', 'id'], 'idx_operation_notification_intervention');
        $notices->addForeignKeyConstraint('site', ['site_id'], ['id'], ['onDelete' => 'CASCADE']);
        $notices->addForeignKeyConstraint('intervention', ['intervention_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('operation_notification');
        $schema->dropTable('operation_notification_settings');
    }
}
