<?php

declare(strict_types=1);

namespace OCA\Opds\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Shelves: lists of books that users put together themselves, in their own order.
 * A shelf with a token can be read without signing in, for example by a TRMNL screen.
 */
class Version11500Date20261222000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('opds_shelves')) {
            $table = $schema->createTable('opds_shelves');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            $table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
            $table->addColumn('token', Types::STRING, ['notnull' => false, 'length' => 64]);
            $table->addColumn('updated', Types::BIGINT, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['user_id'], 'opds_shelves_user');
            $table->addUniqueIndex(['token'], 'opds_shelves_token');
        }
        if (!$schema->hasTable('opds_shelf_books')) {
            $table = $schema->createTable('opds_shelf_books');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('shelf_id', Types::BIGINT, ['notnull' => true]);
            // The book as the index knows it, and one of its files, which keeps its id when it is renamed or moved
            $table->addColumn('work', Types::STRING, ['notnull' => true, 'length' => 40]);
            $table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
            $table->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['shelf_id', 'position'], 'opds_shelf_books_shelf');
        }
        return $schema;
    }
}
