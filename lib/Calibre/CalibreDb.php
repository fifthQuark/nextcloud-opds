<?php

declare(strict_types=1);

namespace OCA\Opds\Calibre;

/**
 * Reads and changes an opened metadata.db. Knows nothing about Nextcloud; the
 * files belonging to the library are handled by CalibreLibrary.
 */
class CalibreDb {
    /** Schema versions (PRAGMA user_version) that can be changed: Calibre 4 to 9 (28 since 9.16) */
    private const MIN_VERSION = 23;
    private const MAX_VERSION = 28;

    public const FIELDS = ['title', 'sort', 'authors', 'author_sort', 'series', 'series_index', 'tags', 'publisher', 'pubdate', 'languages', 'comments', 'rating', 'identifiers'];

    /** Part of every revision. Increase it when more is read from a record, so that known books are read again */
    private const READER = 2;

    private Sqlite $db;
    /** @var list<array{id: int, label: string, name: string, type: string, normalized: bool, hierarchy: bool, order: array<string,int>}>|null */
    private ?array $columns = null;
    private ?string $structure = null;

    public function __construct(string $path, private \DateTimeZone $timezone) {
        $this->db = new Sqlite($path);
        try {
            $tables = array_column($this->db->query("SELECT name FROM sqlite_master WHERE type = 'table'"), 'name');
        } catch (\Throwable $e) {
            $this->db->close();
            throw new CalibreException('metadata.db is not a readable Calibre database');
        }
        foreach (['books', 'authors', 'data', 'books_authors_link', 'identifiers', 'languages', 'metadata_dirtied'] as $table) {
            if (!in_array($table, $tables, true)) {
                $this->db->close();
                throw new CalibreException('metadata.db is not a Calibre database of a supported version');
            }
        }
    }

    public static function create(string $path, \DateTimeZone $timezone): self {
        $schema = file_get_contents(__DIR__ . '/../../resources/calibre-metadata.sql');
        if ($schema === false) {
            throw new CalibreException('The schema of the Calibre database is missing from the app');
        }
        $sqlite = new Sqlite($path);
        try {
            $sqlite->exec($schema);
            $sqlite->run('INSERT INTO library_id (uuid) VALUES (?)', [Naming::uuid4()]);
        } catch (\Throwable $e) {
            throw new CalibreException('SQLite on this server cannot create a Calibre database: ' . $e->getMessage());
        } finally {
            $sqlite->close();
        }
        return new self($path, $timezone);
    }

    public function close(): void {
        $this->db->close();
    }

    /** @return string '' when the database can be changed, otherwise the reason why not */
    public function readOnlyReason(): string {
        $version = (int)$this->db->value('PRAGMA user_version');
        if ($version > self::MAX_VERSION) {
            return 'This library was made by a newer version of Calibre than this app knows, so it can only be read';
        }
        if ($version < self::MIN_VERSION) {
            return 'This library was made by an old version of Calibre. Open it once in a current Calibre to make it editable';
        }
        return '';
    }

    /**
     * Whether the Calibre that last opened the library keeps deleted books in a ".caltrash"
     * folder of the library: every version since 7.0 (schema 26) does, some 6.x versions too.
     * Calibre 5 and 6 libraries have schema 25, and Calibre 5 counts the folder as a broken book.
     */
    public function hasTrash(): bool {
        return (int)$this->db->value('PRAGMA user_version') >= 26;
    }

    /**
     * Runs changes as one transaction and checks that the file is sound afterwards.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $fn();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        foreach (['books', 'data', 'authors', 'books_authors_link'] as $table) {
            if ($this->db->value('PRAGMA quick_check(' . $table . ')') !== 'ok') {
                throw new CalibreException('The Calibre database is damaged. Nothing was changed; use "Check library" in Calibre');
            }
        }
        // The file is uploaded as a whole, so nothing may be left in a side file
        $this->db->query('PRAGMA journal_mode = DELETE');
        return $result;
    }

    /** A part of a transaction that can fail on its own. */
    public function savepoint(callable $fn): void {
        $this->db->exec('SAVEPOINT part');
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK TO part');
            $this->db->exec('RELEASE part');
            throw $e;
        }
        $this->db->exec('RELEASE part');
    }

    // ---------------------------------------------------------------- reading

    /** @return array<string,true> keys of the paths of all book folders */
    public function bookFolders(): array {
        $map = [];
        foreach ($this->db->query("SELECT path FROM books WHERE path != ''") as $row) {
            $map[self::pathKey((string)$row['path'])] = true;
        }
        return $map;
    }

    /** @return array<string,int> relative path of every book file, lower-cased => book id */
    public function filePaths(): array {
        $map = [];
        foreach ($this->db->query('SELECT b.id, b.path, d.name, d.format FROM data d JOIN books b ON b.id = d.book') as $row) {
            $map[self::pathKey((string)$row['path'] . '/' . $row['name'] . '.' . $row['format'])] = (int)$row['id'];
        }
        return $map;
    }

    public static function pathKey(string $path): string {
        $path = mb_strtolower(trim($path, '/'));
        return class_exists(\Normalizer::class) ? (\Normalizer::normalize($path) ?: $path) : $path;
    }

    /** @return array<int,string> book id => revision that changes with every edit */
    public function revisions(): array {
        $map = [];
        foreach ($this->db->query('SELECT id, last_modified, path FROM books') as $row) {
            $map[(int)$row['id']] = $this->revision($row);
        }
        return $map;
    }

    public function count(): int {
        return (int)$this->db->value('SELECT COUNT(*) FROM books');
    }

    /** @return array<string,mixed>|null */
    public function get(int $id): ?array {
        $row = $this->db->query('SELECT * FROM books WHERE id = ?', [$id])[0] ?? null;
        if ($row === null) {
            return null;
        }
        $column = fn (string $sql): array => array_map('strval', array_column($this->db->query($sql, [$id]), 'v'));
        $identifiers = [];
        foreach ($this->db->query('SELECT type, val FROM identifiers WHERE book = ? ORDER BY type', [$id]) as $r) {
            $identifiers[(string)$r['type']] = (string)$r['val'];
        }
        $authorSorts = [];
        foreach ($this->db->query('SELECT a.name, a.sort FROM books_authors_link l JOIN authors a ON a.id = l.author WHERE l.book = ?', [$id]) as $r) {
            if (trim((string)$r['sort']) !== '') {
                $authorSorts[str_replace('|', ',', (string)$r['name'])] = str_replace('|', ',', (string)$r['sort']);
            }
        }
        $formats = [];
        foreach ($this->db->query('SELECT format, name FROM data WHERE book = ? ORDER BY format', [$id]) as $r) {
            $formats[strtoupper((string)$r['format'])] = (string)$r['name'];
        }
        $series = $column('SELECT s.name AS v FROM books_series_link l JOIN series s ON s.id = l.series WHERE l.book = ?')[0] ?? '';
        return [
            'id' => $id,
            'uuid' => (string)$row['uuid'],
            'path' => (string)$row['path'],
            'has_cover' => (bool)$row['has_cover'],
            'timestamp' => (string)$row['timestamp'],
            'rev' => $this->revision($row),
            'title' => (string)$row['title'],
            'sort' => (string)$row['sort'],
            // Calibre stores a comma inside a name as |
            'authors' => array_map(static fn (string $a): string => str_replace('|', ',', $a),
                $column('SELECT a.name AS v FROM books_authors_link l JOIN authors a ON a.id = l.author WHERE l.book = ? ORDER BY l.id')),
            'author_sort' => (string)$row['author_sort'],
            'author_sorts' => $authorSorts,
            'series' => $series,
            'series_index' => $series !== '' ? (float)$row['series_index'] : 0.0,
            'tags' => $column('SELECT t.name AS v FROM books_tags_link l JOIN tags t ON t.id = l.tag WHERE l.book = ? ORDER BY t.name'),
            'publisher' => $column('SELECT p.name AS v FROM books_publishers_link l JOIN publishers p ON p.id = l.publisher WHERE l.book = ?')[0] ?? '',
            'pubdate' => $this->dateFromDb((string)$row['pubdate']),
            'pubdate_utc' => (string)$row['pubdate'],
            'languages' => $column('SELECT g.lang_code AS v FROM books_languages_link l JOIN languages g ON g.id = l.lang_code WHERE l.book = ? ORDER BY l.item_order'),
            'comments' => $column('SELECT text AS v FROM comments WHERE book = ?')[0] ?? '',
            'rating' => (int)($column('SELECT r.rating AS v FROM books_ratings_link l JOIN ratings r ON r.id = l.rating WHERE l.book = ?')[0] ?? 0),
            'identifiers' => $identifiers,
            'formats' => $formats,
            'custom' => $this->custom($id),
            'columns' => $this->stored($id),
            'fields' => $this->editable($id),
            'tags_hierarchy' => $this->tagsHierarchy(),
        ];
    }

    /**
     * Custom columns. Columns built from a template ("composite") have no stored values.
     *
     * @return list<array{id: int, label: string, name: string, type: string, normalized: bool, hierarchy: bool, order: array<string,int>, multiple: bool, names: bool, editable: bool, display: array<string,mixed>}>
     */
    public function columns(): array {
        if ($this->columns !== null) {
            return $this->columns;
        }
        $this->columns = [];
        $nested = $this->hierarchies();
        foreach ($this->optional("SELECT * FROM custom_columns WHERE mark_for_delete = 0 AND datatype <> 'composite' ORDER BY id") as $row) {
            $display = json_decode((string)$row['display'], true);
            $display = is_array($display) ? $display : [];
            $values = is_array($display['enum_values'] ?? null) ? array_values(array_filter($display['enum_values'], 'is_string')) : [];
            $this->columns[] = [
                'id' => (int)$row['id'],
                'label' => (string)$row['label'],
                'name' => (string)$row['name'],
                'type' => (string)$row['datatype'],
                'normalized' => (bool)$row['normalized'],
                'hierarchy' => $row['datatype'] === 'text' && in_array('#' . $row['label'], $nested, true),
                'order' => array_flip($values),
                'multiple' => $row['datatype'] === 'text' && (bool)($row['is_multiple'] ?? false),
                'names' => (bool)($display['is_names'] ?? false),
                'editable' => (bool)($row['editable'] ?? true),
                'display' => $display,
            ];
        }
        return $this->columns;
    }

    /** @return array{id: int, label: string, name: string, type: string, normalized: bool, hierarchy: bool, order: array<string,int>, multiple: bool, names: bool, editable: bool, display: array<string,mixed>}|null */
    public function column(string $label): ?array {
        foreach ($this->columns() as $column) {
            if ($column['label'] === $label) {
                return $column;
            }
        }
        return null;
    }

    /**
     * The names of the items of a field that Calibre can keep notes about, by their ids.
     *
     * @param string $field as Calibre calls it: authors, tags, series, publisher, languages or "#" and the label of a custom column
     * @return array<int,string>
     */
    public function itemNames(string $field): array {
        $sql = match ($field) {
            'authors' => 'SELECT id, name AS v FROM authors',
            'tags' => 'SELECT id, name AS v FROM tags',
            'series' => 'SELECT id, name AS v FROM series',
            'publisher' => 'SELECT id, name AS v FROM publishers',
            'languages' => 'SELECT id, lang_code AS v FROM languages',
            default => null,
        };
        if ($sql === null && str_starts_with($field, '#')) {
            $column = $this->column(substr($field, 1));
            if ($column !== null && $column['normalized'] && $column['type'] !== 'rating') {
                $sql = 'SELECT id, value AS v FROM custom_column_' . $column['id'];
            }
        }
        $names = [];
        foreach ($sql !== null ? $this->optional($sql) : [] as $row) {
            $names[(int)$row['id']] = (string)$row['v'];
        }
        return $names;
    }

    public function tagsHierarchy(): bool {
        return in_array('tags', $this->hierarchies(), true);
    }

    /** A preference of the library, as Calibre stores it (JSON); null when it is not set */
    public function pref(string $key): mixed {
        $json = $this->optional('SELECT val FROM preferences WHERE key = ?', [$key])[0]['val'] ?? null;
        return is_string($json) ? json_decode($json, true) : null;
    }

    /**
     * The virtual libraries, saved searches and user categories of the library, each with the ids of the
     * books it holds, or why it cannot be shown. A user category also lists its items.
     *
     * @return array{virtual: array<string,array{query: string, ids: list<int>, error: string}>, saved: array<string,array{query: string, ids: list<int>, error: string}>, category: array<string,array{query: string, ids: list<int>, error: string, items: list<array{0: string, 1: string}>}>}
     */
    public function searches(?\DateTimeImmutable $now = null): array {
        $virtual = $this->pref('virtual_libraries');
        $saved = $this->pref('saved_searches');
        $categories = $this->pref('user_categories');
        $virtual = is_array($virtual) ? array_filter($virtual, 'is_string') : [];
        $saved = is_array($saved) ? array_filter($saved, 'is_string') : [];
        $categories = is_array($categories) ? array_filter($categories, 'is_array') : [];
        $out = ['virtual' => [], 'saved' => [], 'category' => []];
        if ($virtual === [] && $saved === [] && $categories === []) {
            return $out;
        }
        $matcher = $this->matcher($virtual, $saved, $now);
        foreach (['virtual' => $virtual, 'saved' => $saved] as $kind => $list) {
            foreach ($list as $name => $query) {
                $entry = ['query' => $query, 'ids' => [], 'error' => ''];
                try {
                    $entry['ids'] = $kind === 'virtual' ? $matcher->virtualLibrary((string)$name) : $matcher->search($query);
                } catch (Search\SearchException $e) {
                    $entry['error'] = $e->getMessage();
                }
                $out[$kind][(string)$name] = $entry;
            }
        }
        foreach ($categories as $name => $items) {
            $list = [];
            foreach ($items as $item) {
                if (is_array($item) && is_string($item[0] ?? null) && is_string($item[1] ?? null)) {
                    $list[] = [$item[0], $item[1]];
                }
            }
            $out['category'][(string)$name] = ['query' => '', 'ids' => $matcher->category((string)$name), 'error' => '', 'items' => $list];
        }
        return $out;
    }

    /**
     * Everything a search can look at, read with a few queries for the whole library.
     *
     * @param array<string,string> $virtual
     * @param array<string,string> $saved
     */
    public function matcher(array $virtual = [], array $saved = [], ?\DateTimeImmutable $now = null): Search\Matcher {
        $books = [];
        foreach ($this->db->query('SELECT id, title, sort, author_sort, timestamp, pubdate, last_modified, series_index, uuid, has_cover FROM books') as $row) {
            $books[(int)$row['id']] = [
                'id' => (int)$row['id'], 'title' => (string)$row['title'], 'sort' => $row['sort'] === null ? null : (string)$row['sort'],
                'author_sort' => $row['author_sort'] === null ? null : (string)$row['author_sort'], 'timestamp' => $row['timestamp'],
                'pubdate' => $row['pubdate'], 'last_modified' => $row['last_modified'], 'series_index' => (float)$row['series_index'],
                'uuid' => $row['uuid'], 'cover' => (bool)$row['has_cover'], 'comments' => null, 'size' => null, 'pages' => null,
                'authors' => [], 'tags' => [], 'formats' => [], 'languages' => [], 'identifiers' => [],
                'series' => null, 'publisher' => null, 'rating' => null, 'custom' => [], 'custom_index' => [],
            ];
        }
        $each = function (string $sql, callable $fn) use (&$books): void {
            foreach ($this->optional($sql) as $row) {
                $id = (int)$row['book'];
                if (isset($books[$id])) {
                    $fn($books[$id], $row);
                }
            }
        };
        $each('SELECT l.book, a.name FROM books_authors_link l JOIN authors a ON a.id = l.author ORDER BY l.id', static function (array &$b, array $r): void {
            $b['authors'][] = str_replace('|', ',', (string)$r['name']);
        });
        $each('SELECT l.book, t.name FROM books_tags_link l JOIN tags t ON t.id = l.tag', static function (array &$b, array $r): void {
            $b['tags'][] = (string)$r['name'];
        });
        $each('SELECT l.book, s.name FROM books_series_link l JOIN series s ON s.id = l.series', static function (array &$b, array $r): void {
            $b['series'] = (string)$r['name'];
        });
        $each('SELECT l.book, p.name FROM books_publishers_link l JOIN publishers p ON p.id = l.publisher', static function (array &$b, array $r): void {
            $b['publisher'] = (string)$r['name'];
        });
        $each('SELECT l.book, r.rating FROM books_ratings_link l JOIN ratings r ON r.id = l.rating', static function (array &$b, array $r): void {
            $b['rating'] = $r['rating'] === null ? null : (int)$r['rating'];
        });
        $each('SELECT l.book, g.lang_code FROM books_languages_link l JOIN languages g ON g.id = l.lang_code ORDER BY l.item_order', static function (array &$b, array $r): void {
            $b['languages'][] = (string)$r['lang_code'];
        });
        $each('SELECT book, format, uncompressed_size FROM data', static function (array &$b, array $r): void {
            $b['formats'][] = strtoupper((string)$r['format']);
            $b['size'] = max($b['size'] ?? 0, (int)$r['uncompressed_size']);
        });
        $each('SELECT book, type, val FROM identifiers', static function (array &$b, array $r): void {
            $b['identifiers'][(string)$r['type']] = (string)$r['val'];
        });
        $each('SELECT book, text FROM comments', static function (array &$b, array $r): void {
            $b['comments'] = $r['text'] === null ? null : (string)$r['text'];
        });
        $each('SELECT book, pages FROM books_pages_link', static function (array &$b, array $r): void {
            $b['pages'] = $r['pages'] === null ? null : (int)$r['pages'];
        });
        $columns = [];
        foreach ($this->columns() as $c) {
            $label = mb_strtolower($c['label']);
            $columns[$label] = ['type' => $c['type'], 'multiple' => $c['multiple'], 'normalized' => $c['normalized'],
                'half' => $c['type'] === 'rating' && (bool)($c['display']['allow_half_stars'] ?? false)];
            $table = 'custom_column_' . $c['id'];
            $extra = $c['type'] === 'series' ? ', l.extra AS x' : '';
            $sql = $c['normalized']
                ? "SELECT l.book, v.value AS v$extra FROM books_{$table}_link l JOIN $table v ON v.id = l.value ORDER BY l.id"
                : "SELECT book, value AS v FROM $table";
            $type = $c['type'];
            $each($sql, static function (array &$b, array $r) use ($label, $type): void {
                if ($r['v'] === null || $r['v'] === '') {
                    return;
                }
                $b['custom'][$label][] = match ($type) {
                    'bool' => (int)$r['v'] === 1,
                    'int', 'rating' => (int)$r['v'],
                    'float' => (float)$r['v'],
                    default => (string)$r['v'],
                };
                if (array_key_exists('x', $r)) {
                    $b['custom_index'][$label] = $r['x'] === null ? 1.0 : (float)$r['x'];
                }
            });
        }
        $prefs = [
            'virtual_libraries' => $virtual,
            'saved_searches' => $saved,
            'grouped_search_terms' => $this->pref('grouped_search_terms') ?? [],
            'user_categories' => $this->pref('user_categories') ?? [],
            'bools_are_tristate' => $this->pref('bools_are_tristate') ?? true,
        ];
        return new Search\Matcher($books, $columns, $prefs, $this->timezone, $now);
    }

    /** @return list<string> categories in which "A.B" means B below A: "tags", "#label" */
    private function hierarchies(): array {
        $json = $this->optional("SELECT val FROM preferences WHERE key = 'categories_using_hierarchy'")[0]['val'] ?? '';
        $list = json_decode((string)$json, true);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** @return list<array{label: string, name: string, type: string, hierarchy: bool, order: array<string,int>, values: list<string>, text: string}> columns in which the book has a value */
    private function custom(int $id): array {
        $out = [];
        foreach ($this->columns() as $column) {
            $table = 'custom_column_' . $column['id'];
            $extra = $column['type'] === 'series' ? ', l.extra AS x' : '';
            $rows = $this->optional($column['normalized']
                ? "SELECT c.value AS v$extra FROM books_{$table}_link l JOIN $table c ON c.id = l.value WHERE l.book = ? ORDER BY l.id"
                : "SELECT value AS v FROM $table WHERE book = ?", [$id]);
            $values = [];
            $texts = [];
            foreach ($rows as $row) {
                $value = trim((string)match ($column['type']) {
                    'bool' => $row['v'] === null ? '' : ((int)$row['v'] === 1 ? 'Yes' : 'No'),
                    'datetime' => $this->dateFromDb((string)$row['v']),
                    'rating' => (int)$row['v'] > 0 ? (int)$row['v'] : '',
                    'float' => is_numeric($row['v']) ? self::number((float)$row['v']) : '',
                    default => $row['v'],
                });
                if ($value !== '') {
                    $values[] = $value;
                    $texts[] = isset($row['x']) ? $value . ' [' . self::number((float)$row['x']) . ']' : $value;
                }
            }
            if ($values !== []) {
                $out[] = ['label' => $column['label'], 'name' => $column['name'], 'type' => $column['type'], 'hierarchy' => $column['hierarchy'],
                    'order' => $column['order'], 'values' => $values, 'text' => implode(', ', $texts)];
            }
        }
        return $out;
    }

    /**
     * The stored values of every custom column, as Calibre keeps them in metadata.opf.
     *
     * @return list<array{label: string, name: string, type: string, multiple: bool, names: bool, editable: bool, display: array<string,mixed>, id: int, value: mixed, extra: ?float}>
     */
    private function stored(int $id): array {
        $out = [];
        foreach ($this->columns() as $column) {
            $table = 'custom_column_' . $column['id'];
            $extra = $column['type'] === 'series' ? ', l.extra AS x' : '';
            $rows = $this->optional($column['normalized']
                ? "SELECT c.value AS v$extra FROM books_{$table}_link l JOIN $table c ON c.id = l.value WHERE l.book = ? ORDER BY l.id"
                : "SELECT value AS v FROM $table WHERE book = ?", [$id]);
            $values = [];
            foreach ($rows as $row) {
                if ($row['v'] !== null && $row['v'] !== '') {
                    $values[] = match ($column['type']) {
                        'bool' => (int)$row['v'] === 1,
                        'int', 'rating' => (int)$row['v'],
                        'float' => (float)$row['v'],
                        default => (string)$row['v'],
                    };
                }
            }
            $value = $column['multiple'] ? $values : ($values[0] ?? null);
            if ($column['type'] === 'rating' && $value === 0) {
                $value = null;
            }
            $out[] = array_intersect_key($column, array_flip(['id', 'label', 'name', 'type', 'multiple', 'names', 'editable', 'display'])) + [
                'value' => $value,
                'extra' => $column['type'] === 'series' && $value !== null ? (float)($rows[0]['x'] ?? 1.0) : null,
            ];
        }
        return $out;
    }

    /**
     * Custom columns as the editor shows them: dates in the time zone of the user, descriptions as text.
     *
     * @return list<array<string,mixed>>
     */
    private function editable(int $id): array {
        $out = [];
        foreach ($this->stored($id) as $c) {
            $value = $c['value'];
            if ($c['type'] === 'datetime') {
                $value = $value !== null ? $this->dateFromDb((string)$value) : '';
            } elseif ($c['type'] === 'comments' && $value !== null && self::isHtml($c['display'])) {
                $value = \OCA\Opds\Metadata\Text::plain((string)$value, 100000);
            }
            $out[] = [
                'label' => $c['label'],
                'name' => $c['name'],
                'type' => $c['type'],
                'multiple' => $c['multiple'],
                'names' => $c['names'],
                'editable' => $c['editable'],
                'values' => array_values(array_filter(array_map('strval', array_keys($this->columnOrder($c['label']))), static fn (string $v): bool => $v !== '')),
                'half' => (bool)($c['display']['allow_half_stars'] ?? false),
                'formatted' => $c['type'] === 'comments' && $c['value'] !== null && self::isHtml($c['display'])
                    && preg_match('/<(?!\/?(p|br|div)\b)[a-z]/i', (string)$c['value']) === 1,
                'value' => $value ?? ($c['multiple'] ? [] : ''),
                'index' => $c['extra'],
            ];
        }
        return $out;
    }

    /**
     * The custom columns that can be edited, as editable() gives them for a book without values.
     *
     * @return list<array<string,mixed>>
     */
    public function columnFields(): array {
        $out = [];
        foreach ($this->columns() as $c) {
            if (!$c['editable']) {
                continue;
            }
            $out[] = [
                'label' => $c['label'],
                'name' => $c['name'],
                'type' => $c['type'],
                'multiple' => $c['multiple'],
                'names' => $c['names'],
                'editable' => true,
                'values' => array_values(array_filter(array_map('strval', array_keys($c['order'])), static fn (string $v): bool => $v !== '')),
                'half' => (bool)($c['display']['allow_half_stars'] ?? false),
                'formatted' => false,
                'value' => $c['multiple'] ? [] : '',
                'index' => null,
            ];
        }
        return $out;
    }

    /** @return array<string,int> */
    private function columnOrder(string $label): array {
        return $this->column($label)['order'] ?? [];
    }

    /** Long-text columns hold HTML unless the user chose plain text or Markdown for them. */
    public static function isHtml(array $display): bool {
        return ($display['interpret_as'] ?? 'html') === 'html';
    }

    private static function number(float $n): string {
        return floor($n) === $n && abs($n) < 1e15 ? sprintf('%.0F', $n) : rtrim(rtrim(sprintf('%.4F', $n), '0'), '.');
    }

    /**
     * For tables that are not needed to show a book.
     *
     * @param list<mixed> $params
     * @return list<array<string,mixed>>
     */
    private function optional(string $sql, array $params = []): array {
        try {
            return $this->db->query($sql, $params);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Id of a book with the same title and first author, 0 if there is none. */
    public function findSame(string $title, string $author): int {
        foreach ($this->db->query('SELECT id FROM books WHERE title = ? COLLATE NOCASE', [$title]) as $row) {
            $names = $this->get((int)$row['id'])['authors'] ?? [];
            if (Naming::sameName($names[0] ?? 'Unknown', $author)) {
                return (int)$row['id'];
            }
        }
        return 0;
    }

    /** Whether another book uses this folder. */
    public function pathInUse(string $path, int $exceptId): bool {
        return (int)$this->db->value('SELECT COUNT(*) FROM books WHERE path = ? COLLATE NOCASE AND id <> ?', [$path, $exceptId]) > 0;
    }

    /**
     * @param string $kind authors, series, tags, publishers, or "#label" of a custom column
     * @return list<string> existing names for suggestions while editing
     */
    public function names(string $kind): array {
        [$table, $column] = $this->category($kind, true);
        $names = array_map('strval', array_column($this->db->query("SELECT $column AS name FROM $table ORDER BY $column LIMIT 5000"), 'name'));
        return $kind === 'authors' ? array_map(static fn (string $n): string => str_replace('|', ',', $n), $names) : $names;
    }

    /** @return array<string,list<string>> label => existing values, for the custom columns that have a list of them */
    public function customNames(): array {
        $out = [];
        foreach ($this->columns() as $column) {
            if ($column['editable'] && in_array($column['type'], ['text', 'series'], true)) {
                $out[$column['label']] = $this->names('#' . $column['label']);
            }
        }
        return $out;
    }

    /** Whether a book has this author, series, tag, publisher or value of a custom column. */
    public function has(string $kind, string $name): bool {
        try {
            [$table, $column] = $this->category($kind);
        } catch (CalibreException $e) {
            return false;
        }
        return $this->db->value("SELECT id FROM $table WHERE $column = ?", [$kind === 'authors' ? str_replace(',', '|', $name) : $name]) !== null;
    }

    /**
     * Tables of a kind of name.
     *
     * @param bool $values also custom columns that are not renamed, like ratings and fixed lists
     * @return array{0: string, 1: string, 2: string, 3: string} table, its column with the name, link table, its column with the id
     */
    private function category(string $kind, bool $values = false): array {
        if (in_array($kind, ['authors', 'series', 'tags', 'publishers'], true)) {
            return [$kind, 'name', 'books_' . $kind . '_link', match ($kind) {
                'authors' => 'author', 'tags' => 'tag', 'publishers' => 'publisher', default => 'series',
            }];
        }
        $column = str_starts_with($kind, '#') ? $this->column(substr($kind, 1)) : null;
        if ($column === null || !$column['normalized'] || (!$values && !in_array($column['type'], ['text', 'series'], true))) {
            throw new CalibreException('Names of this kind cannot be changed');
        }
        if (!$column['editable']) {
            throw new CalibreException('The column "' . $column['name'] . '" cannot be edited');
        }
        $table = 'custom_column_' . $column['id'];
        return [$table, 'value', 'books_' . $table . '_link', 'value'];
    }

    // ---------------------------------------------------------------- writing

    /**
     * Changes the given fields of a book and leaves all others alone.
     *
     * @param array<string,mixed> $c any of FIELDS
     */
    public function update(int $id, array $c): void {
        $old = $this->get($id);
        if ($old === null) {
            throw new CalibreException('This book is no longer in the Calibre database');
        }
        $lang = (array_key_exists('languages', $c) ? $c['languages'] : $old['languages'])[0] ?? 'eng';
        if (array_key_exists('title', $c) && $c['title'] !== $old['title']) {
            $this->db->run('UPDATE books SET title = ? WHERE id = ?', [$c['title'], $id]);
            $c['sort'] ??= '';
        }
        if (array_key_exists('sort', $c)) {
            $sort = $c['sort'] !== '' ? $c['sort'] : Naming::titleSort((string)($c['title'] ?? $old['title']), $lang);
            $this->db->run('UPDATE books SET sort = ? WHERE id = ?', [$sort, $id]);
        }
        if (array_key_exists('authors', $c) && $c['authors'] !== $old['authors']) {
            $this->setAuthors($id, $c['authors']);
            $c['author_sort'] ??= '';
        }
        if (array_key_exists('author_sort', $c)) {
            $this->db->run('UPDATE books SET author_sort = ? WHERE id = ?', [$c['author_sort'] !== '' ? $c['author_sort'] : $this->authorSortOf($id), $id]);
        }
        if (array_key_exists('series', $c)) {
            $this->setLinks($id, 'series', 'series', $c['series'] !== '' ? [$c['series']] : []);
            if ($c['series'] === '') {
                $c['series_index'] = 1.0;
            }
        }
        if (array_key_exists('series_index', $c)) {
            $this->db->run('UPDATE books SET series_index = ? WHERE id = ?', [(float)$c['series_index'], $id]);
        }
        if (array_key_exists('tags', $c)) {
            $this->setLinks($id, 'tags', 'tag', $c['tags']);
        }
        if (array_key_exists('publisher', $c)) {
            $this->setLinks($id, 'publishers', 'publisher', $c['publisher'] !== '' ? [$c['publisher']] : []);
        }
        if (array_key_exists('languages', $c)) {
            $this->setLanguages($id, $c['languages']);
        }
        if (array_key_exists('pubdate', $c)) {
            $this->db->run('UPDATE books SET pubdate = ? WHERE id = ?', [$this->dateToDb((string)$c['pubdate']), $id]);
        }
        if (array_key_exists('comments', $c)) {
            $this->db->run('DELETE FROM comments WHERE book = ?', [$id]);
            if ($c['comments'] !== '') {
                $this->db->run('INSERT INTO comments (book, text) VALUES (?, ?)', [$id, $c['comments']]);
            }
        }
        if (array_key_exists('rating', $c)) {
            $this->setRating($id, (int)$c['rating']);
        }
        if (array_key_exists('identifiers', $c)) {
            $this->db->run('DELETE FROM identifiers WHERE book = ?', [$id]);
            foreach ($c['identifiers'] as $type => $value) {
                $this->db->run('INSERT INTO identifiers (book, type, val) VALUES (?, ?, ?)', [$id, (string)$type, (string)$value]);
            }
        }
        foreach (is_array($c['custom'] ?? null) ? $c['custom'] : [] as $label => $value) {
            $column = $this->column((string)$label) ?? throw new CalibreException('The column "' . $label . '" is not in this library any more');
            if (!$column['editable']) {
                throw new CalibreException('The column "' . $column['name'] . '" cannot be edited');
            }
            $this->setCustom($id, $column, FieldReader::column($column, $value));
        }
        $this->touch($id);
    }

    /**
     * Changes several books at once, the way Calibre's bulk metadata editor does. Books that would
     * end up as they were are left alone, and so are custom columns that this library does not have.
     *
     * @param list<int> $ids in the order in which they are numbered in a series
     * @param array<string,mixed> $spec see FieldReader::bulk()
     * @return list<int> the books that changed
     */
    public function bulk(array $ids, array $spec): array {
        // label => [column, checked value, value as given]; checked once here, so that a wrong
        // value stops before any book changes
        $columns = ['custom' => [], 'custom_add' => [], 'custom_remove' => []];
        foreach (array_keys($columns) as $key) {
            foreach ($spec[$key] ?? [] as $label => $value) {
                $column = $this->column((string)$label);
                if ($column === null) {
                    continue;
                }
                if (!$column['editable']) {
                    throw new CalibreException('The column "' . $column['name'] . '" cannot be edited');
                }
                if ($key !== 'custom' && !$column['multiple']) {
                    throw new CalibreException('Values can only be added to or removed from columns with several values, which "' . $column['name'] . '" is not');
                }
                $columns[$key][(string)$label] = [$column, FieldReader::column($column, $value), $value];
            }
        }
        ['custom' => $set, 'custom_add' => $add, 'custom_remove' => $remove] = $columns;
        $lower = static fn (array $list): array => array_map('mb_strtolower', $list);
        $merge = static function (array $current, array $removed, array $added, bool $clear) use ($lower): array {
            $out = $clear ? [] : array_values(array_filter($current, static fn (string $v): bool => !in_array(mb_strtolower($v), $lower($removed), true)));
            foreach ($added as $value) {
                if (!in_array(mb_strtolower($value), $lower($out), true)) {
                    $out[] = $value;
                }
            }
            return $out;
        };
        $number = $spec['series_start'] ?? null;
        $changed = [];
        foreach (array_values(array_unique($ids)) as $id) {
            $old = $this->get($id);
            if ($old === null) {
                continue;
            }
            $fields = array_intersect_key($spec, array_flip(['authors', 'series', 'publisher', 'pubdate', 'languages', 'rating']));
            if ($number !== null) {
                $fields['series_index'] = $number;
                $number = round($number + 1, 2);
            }
            if (isset($spec['tags_add']) || isset($spec['tags_remove']) || isset($spec['tags_clear'])) {
                $fields['tags'] = $merge($old['tags'], $spec['tags_remove'] ?? [], $spec['tags_add'] ?? [], (bool)($spec['tags_clear'] ?? false));
            }
            $stored = array_column($old['columns'], null, 'label');
            foreach ($set as $label => [$column, $checked, $value]) {
                if ($column['type'] === 'series' && $checked['value'] !== '') {
                    // Books keep their number, as with the series of the book
                    $value = ['value' => $checked['value'], 'index' => $stored[$label]['extra'] ?? 1.0];
                }
                $fields['custom'][$label] = $value;
            }
            foreach (array_unique([...array_keys($add), ...array_keys($remove)]) as $label) {
                if (array_key_exists($label, $set)) {
                    continue;
                }
                $current = array_map('strval', (array)($stored[$label]['value'] ?? []));
                $fields['custom'][$label] = $merge($current, $remove[$label][1] ?? [], $add[$label][1] ?? [], false);
            }

            $this->db->exec('SAVEPOINT book');
            try {
                $this->update($id, $fields);
                $new = $this->get($id);
                // The time stamps differ in any case
                $same = static fn (?array $r): array => array_diff_key($r ?? [], array_flip(['rev', 'pubdate_utc']));
                if ($same($new) === $same($old)) {
                    $this->db->exec('ROLLBACK TO book');
                } else {
                    $changed[] = $id;
                }
            } finally {
                $this->db->exec('RELEASE book');
            }
        }
        return $changed;
    }

    /**
     * Renames an author, series, tag, publisher or value of a custom column in all books, or, if
     * the new name is there already, merges the two the way Calibre does.
     *
     * @param string $kind see names()
     * @return array{books: list<int>, name: string} the books that changed, and the name they have now
     */
    public function rename(string $kind, string $from, string $to): array {
        [$table, $column, $link, $linkColumn] = $this->category($kind);
        if ($kind === 'authors') {
            [$from, $to] = [str_replace(',', '|', $from), str_replace(',', '|', $to)];
        }
        $old = $this->db->query("SELECT id, $column AS name FROM $table WHERE $column = ?", [$from])[0] ?? null;
        $shown = static fn (string $n): string => $kind === 'authors' ? str_replace('|', ',', $n) : $n;
        if ($old === null) {
            return ['books' => [], 'name' => $shown($to)];
        }
        $oldId = (int)$old['id'];
        $books = array_map('intval', array_column($this->db->query("SELECT DISTINCT book FROM $link WHERE $linkColumn = ? ORDER BY book", [$oldId]), 'book'));
        $target = $this->db->value("SELECT id FROM $table WHERE $column = ? AND id <> ?", [$to, $oldId]);
        if ($target === null) {
            if ((string)$old['name'] === $to) {
                return ['books' => [], 'name' => $shown($to)];
            }
            $this->db->run("UPDATE $table SET $column = ? WHERE id = ?", [$to, $oldId]);
            if ($kind === 'authors') {
                $this->db->run('UPDATE authors SET sort = ? WHERE id = ?', [Naming::authorSort(str_replace('|', ',', $to)), $oldId]);
            }
        } else {
            // A book that has both keeps one of them, in the place of the old name
            $this->db->run("DELETE FROM $link WHERE $linkColumn = ? AND book IN (SELECT book FROM $link WHERE $linkColumn = ?)", [(int)$target, $oldId]);
            $this->db->run("UPDATE $link SET $linkColumn = ? WHERE $linkColumn = ?", [(int)$target, $oldId]);
            $this->db->run("DELETE FROM $table WHERE id = ?", [$oldId]);
            // Calibre keeps the spelling of the name that was there
            $to = (string)$this->db->value("SELECT $column FROM $table WHERE id = ?", [(int)$target]);
        }
        foreach ($books as $book) {
            if ($kind === 'authors') {
                $this->db->run('UPDATE books SET author_sort = ? WHERE id = ?', [$this->authorSortOf($book), $book]);
            }
            $this->touch($book);
        }
        return ['books' => $books, 'name' => $shown($to)];
    }

    /** @param array<string,mixed> $fields see FIELDS */
    public function add(array $fields, ?int $added = null): int {
        if (($fields['series'] ?? '') === '') {
            unset($fields['series'], $fields['series_index']);
        }
        $this->db->run('INSERT INTO books (title, series_index, author_sort, pubdate, timestamp) VALUES (?, ?, ?, ?, ?)',
            [$fields['title'], (float)($fields['series_index'] ?? 1.0), '', $this->dateToDb(''), self::now($added)]);
        $id = $this->db->lastId();
        $fields['sort'] ??= '';
        $this->update($id, $fields);
        return $id;
    }

    /** @param array<string,string> $formats format => file name without extension */
    public function setFiles(int $id, string $path, array $formats): void {
        $this->db->run('UPDATE books SET path = ? WHERE id = ?', [$path, $id]);
        foreach ($formats as $format => $name) {
            $this->db->run('UPDATE data SET name = ? WHERE book = ? AND format = ?', [$name, $id, $format]);
        }
        $this->touch($id);
    }

    public function addFormat(int $id, string $format, string $name, int $size): void {
        $this->db->run('INSERT INTO data (book, format, uncompressed_size, name) VALUES (?, ?, ?, ?)', [$id, strtoupper($format), $size, $name]);
        $this->touch($id);
    }

    /** Adds a format, or records the new size of one whose file was replaced. */
    public function putFormat(int $id, string $format, string $name, int $size): void {
        $format = strtoupper($format);
        if ((int)$this->db->value('SELECT COUNT(*) FROM data WHERE book = ? AND format = ?', [$id, $format]) === 0) {
            $this->addFormat($id, $format, $name, $size);
            return;
        }
        $this->db->run('UPDATE data SET uncompressed_size = ?, name = ? WHERE book = ? AND format = ?', [$size, $name, $id, $format]);
        $this->touch($id);
    }

    /**
     * Removes books as Calibre does: everything stored about them, and the authors, series, tags
     * and other names that no book uses any more. Calibre's trigger for this misses tables of newer
     * versions, and the one for custom columns exists only while Calibre has the library open, so
     * every table with a "book" column is cleared here.
     *
     * @param list<int> $ids
     */
    public function remove(array $ids): void {
        if ($ids === []) {
            return;
        }
        $tables = [];
        foreach ($this->db->query("SELECT name FROM sqlite_master WHERE type = 'table'") as $row) {
            $name = (string)$row['name'];
            if (preg_match('/^\w+$/', $name) === 1 && in_array('book', array_column($this->db->query('PRAGMA table_info("' . $name . '")'), 'name'), true)) {
                $tables[] = $name;
            }
        }
        foreach ($ids as $id) {
            foreach ($tables as $table) {
                $this->db->run("DELETE FROM $table WHERE book = ?", [$id]);
            }
            $this->db->run('DELETE FROM books WHERE id = ?', [$id]);
        }
        foreach (['authors' => 'author', 'series' => 'series', 'tags' => 'tag', 'publishers' => 'publisher', 'ratings' => 'rating', 'languages' => 'lang_code'] as $table => $column) {
            $this->dropUnused($table, $column);
        }
        foreach ($this->columns() as $column) {
            if ($column['normalized']) {
                $table = 'custom_column_' . $column['id'];
                $this->db->run("DELETE FROM $table WHERE id NOT IN (SELECT value FROM books_{$table}_link)");
            }
        }
    }

    public function removeFormat(int $id, string $format): void {
        $this->db->run('DELETE FROM data WHERE book = ? AND format = ?', [$id, strtoupper($format)]);
        $this->touch($id);
    }

    public function setHasCover(int $id, bool $has): void {
        $this->db->run('UPDATE books SET has_cover = ? WHERE id = ?', [$has ? 1 : 0, $id]);
        $this->touch($id);
    }

    // -------------------------------------------------------------- internals

    /** Marks a book as changed, also for Calibre, which then rewrites its metadata.opf. */
    private function touch(int $id): void {
        $this->db->run('UPDATE books SET last_modified = ? WHERE id = ?', [self::now(), $id]);
        $this->db->run('INSERT OR IGNORE INTO metadata_dirtied (book) VALUES (?)', [$id]);
    }

    /** @param list<string> $authors */
    private function setAuthors(int $id, array $authors): void {
        $this->db->run('DELETE FROM books_authors_link WHERE book = ?', [$id]);
        $seen = [];
        foreach ($authors === [] ? ['Unknown'] : $authors as $author) {
            $item = $this->item('authors', str_replace(',', '|', $author), Naming::authorSort($author));
            if (!isset($seen[$item])) {
                $seen[$item] = true;
                $this->db->run('INSERT INTO books_authors_link (book, author) VALUES (?, ?)', [$id, $item]);
            }
        }
        $this->dropUnused('authors', 'author');
    }

    private function authorSortOf(int $id): string {
        $rows = $this->db->query('SELECT a.name, a.sort FROM books_authors_link l JOIN authors a ON a.id = l.author WHERE l.book = ? ORDER BY l.id', [$id]);
        return implode(' & ', array_map(static fn (array $r): string => (string)($r['sort'] !== null && $r['sort'] !== '' ? $r['sort'] : Naming::authorSort(str_replace('|', ',', (string)$r['name']))), $rows));
    }

    /** @param list<string> $values */
    private function setLinks(int $id, string $table, string $column, array $values): void {
        $this->db->run("DELETE FROM books_{$table}_link WHERE book = ?", [$id]);
        $seen = [];
        foreach ($values as $value) {
            $item = $this->item($table, $value);
            if (!isset($seen[$item])) {
                $seen[$item] = true;
                $this->db->run("INSERT INTO books_{$table}_link (book, $column) VALUES (?, ?)", [$id, $item]);
            }
        }
        $this->dropUnused($table, $column);
    }

    /** @param list<string> $codes */
    private function setLanguages(int $id, array $codes): void {
        $this->db->run('DELETE FROM books_languages_link WHERE book = ?', [$id]);
        foreach (array_values(array_unique($codes)) as $order => $code) {
            $item = $this->db->value('SELECT id FROM languages WHERE lang_code = ?', [$code]);
            if ($item === null) {
                $this->db->run('INSERT INTO languages (lang_code) VALUES (?)', [$code]);
                $item = $this->db->lastId();
            }
            $this->db->run('INSERT INTO books_languages_link (book, lang_code, item_order) VALUES (?, ?, ?)', [$id, (int)$item, $order]);
        }
        $this->dropUnused('languages', 'lang_code');
    }

    private function setRating(int $id, int $rating): void {
        $this->db->run('DELETE FROM books_ratings_link WHERE book = ?', [$id]);
        $rating = max(0, min(10, $rating));
        if ($rating > 0) {
            $item = $this->db->value('SELECT id FROM ratings WHERE rating = ?', [$rating]);
            if ($item === null) {
                $this->db->run('INSERT INTO ratings (rating) VALUES (?)', [$rating]);
                $item = $this->db->lastId();
            }
            $this->db->run('INSERT INTO books_ratings_link (book, rating) VALUES (?, ?)', [$id, (int)$item]);
        }
        $this->dropUnused('ratings', 'rating');
    }

    /** @param mixed $value as FieldReader::column() returns it */
    private function setCustom(int $id, array $column, mixed $value): void {
        $table = 'custom_column_' . $column['id'];
        if (!$column['normalized']) {
            $this->db->run("DELETE FROM $table WHERE book = ?", [$id]);
            if ($value !== null && $value !== '') {
                $this->db->run("INSERT INTO $table (book, value) VALUES (?, ?)", [$id, match ($column['type']) {
                    'datetime' => $this->dateToDb((string)$value),
                    'bool' => $value ? 1 : 0,
                    default => $value,
                }]);
            }
            return;
        }
        $link = 'books_' . $table . '_link';
        $index = null;
        if ($column['type'] === 'series') {
            [$value, $index] = [$value['value'], $value['index']];
        }
        $this->db->run("DELETE FROM $link WHERE book = ?", [$id]);
        $seen = [];
        foreach (is_array($value) ? $value : ($value === '' || $value === 0 ? [] : [$value]) as $one) {
            $item = $this->item($table, $one, null, 'value', $link, 'value');
            if (isset($seen[$item])) {
                continue;
            }
            $seen[$item] = true;
            if ($index !== null) {
                $this->db->run("INSERT INTO $link (book, value, extra) VALUES (?, ?, ?)", [$id, $item, (float)$index]);
            } else {
                $this->db->run("INSERT INTO $link (book, value) VALUES (?, ?)", [$id, $item]);
            }
        }
        // As Calibre does when it opens the library
        $this->db->run("DELETE FROM $table WHERE id NOT IN (SELECT value FROM $link)");
    }

    /** Id of the author, series, tag, publisher or value of a custom column, created if needed. */
    private function item(string $table, string|int $name, ?string $sort = null, string $nameColumn = 'name', ?string $link = null, ?string $linkColumn = null): int {
        $row = $this->db->query("SELECT id, $nameColumn AS name FROM $table WHERE $nameColumn = ?", [$name])[0] ?? null;
        if ($row === null) {
            if ($sort !== null) {
                $this->db->run("INSERT INTO $table ($nameColumn, sort) VALUES (?, ?)", [$name, $sort]);
            } else {
                $this->db->run("INSERT INTO $table ($nameColumn) VALUES (?)", [$name]);
            }
            return $this->db->lastId();
        }
        if ((string)$row['name'] !== (string)$name) {
            // Same name in other capitals: only corrected while no other book uses it
            $link ??= 'books_' . $table . '_link';
            $linkColumn ??= match ($table) {
                'authors' => 'author', 'tags' => 'tag', 'publishers' => 'publisher', default => $table,
            };
            if ((int)$this->db->value("SELECT COUNT(*) FROM $link WHERE $linkColumn = ?", [(int)$row['id']]) === 0) {
                $this->db->run("UPDATE $table SET $nameColumn = ? WHERE id = ?", [$name, (int)$row['id']]);
                if ($sort !== null) {
                    $this->db->run("UPDATE $table SET sort = ? WHERE id = ?", [$sort, (int)$row['id']]);
                }
            }
        }
        return (int)$row['id'];
    }

    private function dropUnused(string $table, string $column): void {
        $this->db->run("DELETE FROM $table WHERE id NOT IN (SELECT $column FROM books_{$table}_link)");
    }

    /** @param array<string,mixed> $row */
    private function revision(array $row): string {
        // Removing a column or changing how one is shown does not touch the books themselves
        $this->structure ??= sha1(json_encode([self::READER, $this->columns(), $this->hierarchies()], JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '');
        return 'c' . substr(sha1($row['id'] . '|' . $row['last_modified'] . '|' . $row['path'] . '|' . $this->structure), 0, 24);
    }

    private static function now(?int $time = null): string {
        $utc = new \DateTimeZone('UTC');
        $date = $time !== null && $time > 0 ? (new \DateTimeImmutable('@' . $time))->setTimezone($utc) : new \DateTimeImmutable('now', $utc);
        return $date->format('Y-m-d H:i:s.uP');
    }

    /** Day in the user's time zone; Calibre marks "no date" with the year 101. */
    private function dateFromDb(string $value): string {
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Throwable $e) {
            return '';
        }
        return (int)$date->format('Y') <= 101 ? '' : $date->setTimezone($this->timezone)->format('Y-m-d');
    }

    private function dateToDb(string $value): string {
        if ($value === '') {
            return '0101-01-01 00:00:00+00:00';
        }
        $date = new \DateTimeImmutable($value . ' 00:00:00', $this->timezone);
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
    }
}
