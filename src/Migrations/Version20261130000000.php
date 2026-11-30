<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Sylius\Bundle\CoreBundle\Doctrine\Migrations\AbstractMigration;

final class Version20261130000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create MONEI customer mapping table';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('monei_customer');
        $table->addColumn('customer_id', 'integer');
        $table->addColumn('account_id', 'string', ['length' => 36]);
        $table->addColumn('mode', 'string', ['length' => 4]);
        $table->addColumn('monei_customer_id', 'string', ['length' => 64]);
        $table->setPrimaryKey(['customer_id', 'account_id', 'mode']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('monei_customer');
    }
}
