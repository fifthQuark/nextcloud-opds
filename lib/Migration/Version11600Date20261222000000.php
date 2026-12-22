<?php

declare(strict_types=1);

namespace OCA\Opds\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The notes that Calibre 7 and newer keep about authors, tags, series, publishers and the values
 * of custom columns, as text. The next scan fills the table.
 */
class Version11600Date20261222000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if (!$schema->hasTable('opds_notes')) {
            $table = $schema->createTable('opds_notes');
            $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
            // Id of the folder of the Calibre library
            $table->addColumn('library', Types::BIGINT, ['notnull' => true]);
            // author, subject, series, publisher, language or "#" and the key of a custom column
            $table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 32]);
            $table->addColumn('value', Types::STRING, ['notnull' => true, 'length' => 255]);
            $table->addColumn('note', Types::TEXT, ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['user_id', 'kind', 'value'], 'opds_notes_item');
            $table->addIndex(['user_id', 'library'], 'opds_notes_library');
        }
        return $schema;
    }
}
