<?php

declare(strict_types=1);

namespace OCA\Opds\Service;

use OCA\Opds\AppInfo\Application;
use OCA\Opds\Calibre\CalibreLibrary;
use OCA\Opds\Calibre\CalibreReader;
use OCA\Opds\Calibre\Languages;
use OCA\Opds\Calibre\Sqlite;
use OCA\Opds\Db\Book;
use OCA\Opds\Db\BookFilter;
use OCA\Opds\Metadata\Text;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * The notes that Calibre 7 and newer keep about authors, tags, series, publishers, languages and the
 * values of custom columns, as text. They are read again when the notes or metadata.db of a library
 * change. Images in notes are left out.
 */
class Notes {
    public const TABLE = 'opds_notes';
    private const MAX_LENGTH = 20000;

    public function __construct(
        private IDBConnection $db,
        private Config $config,
        private CalibreLibrary $calibre,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Reads the notes of the libraries that changed after a scan.
     *
     * @param list<CalibreReader> $readers
     * @param bool $partial a library could not be read: keep its notes
     * @return bool whether notes changed
     */
    public function update(string $uid, array $readers, bool $partial): bool {
        $old = json_decode($this->config->getUserValueRaw($uid, 'calibre_notes'), true);
        $old = is_array($old) ? array_filter($old, 'is_string') : [];
        $new = [];
        $changed = false;
        foreach ($readers as $reader) {
            $library = (string)$reader->library->getId();
            try {
                $version = $this->calibre->notesVersion($reader->library);
                if (($old[$library] ?? null) !== $version) {
                    $this->replace($uid, (int)$library, $this->read($reader));
                    $changed = true;
                }
                $new[$library] = $version;
            } catch (\Throwable $e) {
                // Tried again at the next scan
                $new[$library] = '';
                $this->logger->warning('OPDS: cannot read the notes of the Calibre library ' . $reader->library->getPath() . ': ' . $e->getMessage(), ['app' => Application::APP_ID]);
            }
        }
        foreach ($old as $library => $version) {
            if (!isset($new[$library])) {
                if ($partial) {
                    $new[$library] = $version;
                } else {
                    $this->replace($uid, (int)$library, []);
                    $changed = true;
                }
            }
        }
        if ($new !== $old) {
            $this->config->setUserValueRaw($uid, 'calibre_notes', json_encode($new, JSON_THROW_ON_ERROR));
        }
        return $changed;
    }

    /**
     * The note about what a list of books is limited to: one author, series, genre, publisher, language
     * or value of a custom column; for the books of an author in a series, the series.
     */
    public function forFilter(string $uid, BookFilter $f): string {
        if ($f->query !== null) {
            return '';
        }
        if ($f->series !== null) {
            return $this->get($uid, 'series', $f->series);
        }
        $items = [];
        foreach (['author', 'subject', 'publisher', 'language'] as $kind) {
            if ($f->{$kind} !== null) {
                $items[] = [$kind, (string)$f->{$kind}];
            }
        }
        if ($f->column !== null && $f->value !== null) {
            $items[] = ['#' . $f->column, $f->value];
        }
        return count($items) === 1 ? $this->get($uid, $items[0][0], $items[0][1]) : '';
    }

    /** The note about one author, tag and so on, '' when there is none */
    public function get(string $uid, string $kind, string $value): string {
        return $this->find($uid, $kind, [$value])[$value] ?? '';
    }

    /**
     * Notes about several items of one kind.
     *
     * @param list<string> $values
     * @return array<string,string> value => note
     */
    public function find(string $uid, string $kind, array $values): array {
        if ($values === [] || !$this->config->isCalibreEnabled($uid) || !Sqlite::available()) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($values)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('value', 'note')->from(self::TABLE)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
                ->andWhere($qb->expr()->in('value', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
                ->orderBy('id', 'ASC');
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                // Databases may compare without regard to case; the first library wins
                if (in_array((string)$row['value'], $chunk, true)) {
                    $out[(string)$row['value']] ??= (string)$row['note'];
                }
            }
            $result->closeCursor();
        }
        return $out;
    }

    public function deleteAll(string $uid): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))->executeStatement();
        $this->config->setUserValueRaw($uid, 'calibre_notes', '');
    }

    /** The kind of term in the index for a field of Calibre */
    public static function kindOf(string $field): ?string {
        return match (true) {
            $field === 'authors' => 'author',
            $field === 'tags' => 'subject',
            $field === 'series' => 'series',
            $field === 'publisher' => 'publisher',
            $field === 'languages' => 'language',
            str_starts_with($field, '#') && strlen($field) > 1 => '#' . Book::columnKey(substr($field, 1)),
            default => null,
        };
    }

    /** @return list<array{0: string, 1: string, 2: string}> kind, value, note */
    private function read(CalibreReader $reader): array {
        $names = [];
        $out = [];
        foreach ($this->calibre->readNotes($reader->library) as $note) {
            $kind = self::kindOf($note['field']);
            if ($kind === null) {
                continue;
            }
            $names[$note['field']] ??= $reader->itemNames($note['field']);
            $value = $names[$note['field']][$note['item']] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if ($kind === 'language') {
                $value = Languages::fromCalibre($value);
            }
            $text = Text::plain(preg_replace('#<(head|style|script)\b.*?</\1\s*>#is', '', $note['doc']) ?? '', self::MAX_LENGTH);
            if ($text !== '' && mb_strlen($value) <= 255) {
                $out[] = [$kind, $value, $text];
            }
        }
        return $out;
    }

    /** @param list<array{0: string, 1: string, 2: string}> $notes */
    private function replace(string $uid, int $library, array $notes): void {
        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->delete(self::TABLE)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->andWhere($qb->expr()->eq('library', $qb->createNamedParameter($library, IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            foreach ($notes as [$kind, $value, $text]) {
                $qb = $this->db->getQueryBuilder();
                $qb->insert(self::TABLE)->values([
                    'user_id' => $qb->createNamedParameter($uid),
                    'library' => $qb->createNamedParameter($library, IQueryBuilder::PARAM_INT),
                    'kind' => $qb->createNamedParameter($kind),
                    'value' => $qb->createNamedParameter($value),
                    'note' => $qb->createNamedParameter($text),
                ])->executeStatement();
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
