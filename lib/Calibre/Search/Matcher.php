<?php

declare(strict_types=1);

namespace OCA\Opds\Calibre\Search;

use OCA\Opds\Calibre\Languages;

/**
 * Runs searches of Calibre over the books of one library, as calibre/db/search.py does.
 *
 * What only a running Calibre knows (marked books, books on a device, templates) is refused
 * with a SearchException instead of being guessed.
 *
 * @phpstan-type Field array{kind: string, type: string, many: bool, multiple: bool, half?: bool, index?: string}
 */
final class Matcher {
    private const CONTAINS = 0;
    private const EQUALS = 1;
    private const REGEXP = 2;
    private const ACCENT = 3;

    /** Search term => field */
    private const ALIASES = [
        'author' => 'authors', 'comment' => 'comments', 'format' => 'formats', 'identifier' => 'identifiers', 'isbn' => 'identifiers',
        'language' => 'languages', 'tag' => 'tags', 'title_sort' => 'sort', 'date' => 'timestamp',
    ];

    /**
     * Built-in fields. kind: how they are searched; type: Calibre's data type;
     * many: books without a value are not seen at all; multiple: a list of values.
     *
     * @var array<string,Field>
     */
    private const FIELDS = [
        'title' => ['kind' => 'text', 'type' => 'text', 'many' => false, 'multiple' => false],
        'sort' => ['kind' => 'text', 'type' => 'text', 'many' => false, 'multiple' => false],
        'author_sort' => ['kind' => 'text', 'type' => 'text', 'many' => false, 'multiple' => false],
        'authors' => ['kind' => 'text', 'type' => 'text', 'many' => true, 'multiple' => true],
        'tags' => ['kind' => 'text', 'type' => 'text', 'many' => true, 'multiple' => true],
        'formats' => ['kind' => 'text', 'type' => 'text', 'many' => true, 'multiple' => true],
        'languages' => ['kind' => 'text', 'type' => 'text', 'many' => true, 'multiple' => true],
        'identifiers' => ['kind' => 'pairs', 'type' => 'text', 'many' => true, 'multiple' => true],
        'series' => ['kind' => 'text', 'type' => 'series', 'many' => true, 'multiple' => false],
        'publisher' => ['kind' => 'text', 'type' => 'text', 'many' => true, 'multiple' => false],
        'comments' => ['kind' => 'text', 'type' => 'text', 'many' => false, 'multiple' => false],
        'uuid' => ['kind' => 'text', 'type' => 'text', 'many' => false, 'multiple' => false],
        'rating' => ['kind' => 'number', 'type' => 'rating', 'many' => true, 'multiple' => false],
        'series_index' => ['kind' => 'number', 'type' => 'float', 'many' => false, 'multiple' => false],
        'size' => ['kind' => 'number', 'type' => 'float', 'many' => false, 'multiple' => false],
        'cover' => ['kind' => 'number', 'type' => 'int', 'many' => false, 'multiple' => false],
        'pages' => ['kind' => 'number', 'type' => 'int', 'many' => false, 'multiple' => false],
        'id' => ['kind' => 'number', 'type' => 'int', 'many' => false, 'multiple' => false],
        'pubdate' => ['kind' => 'date', 'type' => 'datetime', 'many' => false, 'multiple' => false],
        'timestamp' => ['kind' => 'date', 'type' => 'datetime', 'many' => false, 'multiple' => false],
        'last_modified' => ['kind' => 'date', 'type' => 'datetime', 'many' => false, 'multiple' => false],
    ];

    /** What a search of everything does not look at */
    private const NOT_IN_ALL = ['id', 'uuid'];

    /** Only a running Calibre can answer these */
    private const UNSUPPORTED = [
        'template' => 'a template search', 'marked' => 'marked books', 'ondevice' => 'books on a device',
        'in_tag_browser' => 'the books shown in the Tag browser', 'series_sort' => 'the sort order of series',
    ];

    private const BOOL_VALUES = ['_no', 'false', 'no', 'unchecked', '_unchecked', 'checked', '_checked', '_yes', 'true', 'yes', 'blank', '_blank', '_empty', 'empty'];
    private const BOOL_NO = ['unchecked', '_unchecked', 'no', '_no', 'false'];
    private const BOOL_NO_WITH_TRUE = ['unchecked', '_unchecked', 'no', '_no', 'true'];
    private const BOOL_YES = ['checked', '_checked', 'yes', '_yes', 'true'];
    private const BOOL_EMPTY = ['blank', '_blank', 'empty', '_empty', 'false'];

    /** @var array<string,Field> */
    private array $fields;
    /** @var array<int,true> */
    private array $all;
    /** @var array<string,true> lower-case names before a colon */
    private array $locations = [];
    /** @var array<string,list<string>> lower-case name => locations */
    private array $grouped = [];
    /** @var array<string,true> saved searches being run, against recursion */
    private array $running = [];
    /** @var array<string,array<int,true>> */
    private array $virtualCache = [];
    /** @var array<string,true> */
    private array $virtualRunning = [];
    /** @var array<string,array<int,mixed>> */
    private array $trees = [];

    /**
     * @param array<int,array<string,mixed>> $books id => values of the built-in fields, and 'custom' => label => list of values
     * @param array<string,array{type: string, multiple: bool, normalized: bool, half: bool}> $columns custom columns by lower-case label
     * @param array<string,mixed> $prefs grouped_search_terms, user_categories, bools_are_tristate, virtual_libraries, saved_searches
     */
    public function __construct(
        private array $books,
        array $columns,
        private array $prefs,
        private \DateTimeZone $timezone,
        private ?\DateTimeImmutable $now = null,
    ) {
        $this->fields = self::FIELDS;
        foreach ($columns as $label => $c) {
            $kind = match ($c['type']) {
                'datetime' => 'date',
                'int', 'float', 'rating' => 'number',
                'bool' => 'bool',
                default => 'text',
            };
            $this->fields['#' . $label] = ['kind' => $kind, 'type' => $c['type'], 'many' => $c['normalized'], 'multiple' => $c['multiple'], 'half' => $c['half']];
            if ($c['type'] === 'series') {
                $this->fields['#' . $label . '_index'] = ['kind' => 'number', 'type' => 'float', 'many' => false, 'multiple' => false, 'index' => $label];
            }
        }
        $this->all = array_fill_keys(array_keys($books), true);
        // "sort" and "timestamp" are only known as title_sort and date
        $names = array_diff(array_keys($this->fields), ['sort', 'timestamp']);
        foreach (array_merge($names, array_keys(self::ALIASES), array_keys(self::UNSUPPORTED), ['all', 'search', 'vl']) as $name) {
            $this->locations[mb_strtolower($name)] = true;
        }
        $grouped = $prefs['grouped_search_terms'] ?? [];
        foreach (is_array($grouped) ? $grouped : [] as $name => $list) {
            if (is_array($list)) {
                $this->grouped[mb_strtolower((string)$name)] = array_values(array_map(static fn ($l): string => mb_strtolower(trim((string)$l)), $list));
                $this->locations[mb_strtolower((string)$name)] = true;
            }
        }
        $categories = $prefs['user_categories'] ?? [];
        foreach (is_array($categories) ? $categories : [] as $name => $items) {
            $this->locations['@' . mb_strtolower((string)$name)] = true;
        }
        $this->now ??= new \DateTimeImmutable('now', $timezone);
    }

    /**
     * Ids of the books the search finds.
     *
     * @return list<int>
     */
    public function search(string $query): array {
        $this->running = [];
        $ids = array_keys($this->run($query, $this->all));
        sort($ids);
        return $ids;
    }

    /** @return list<int> */
    public function virtualLibrary(string $name): array {
        $ids = array_keys($this->inVirtualLibrary($name));
        sort($ids);
        return $ids;
    }

    /**
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function run(string $query, array $candidates): array {
        if (trim($query) === '') {
            return $candidates;
        }
        $tree = $this->trees[$query] ??= (new Parser($this->locations))->parse($query);
        return $this->evaluate($tree, $candidates);
    }

    /**
     * @param array<int,mixed> $node
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function evaluate(array $node, array $candidates): array {
        switch ($node[0]) {
            case 'and':
                $left = $this->evaluate($node[1], $candidates);
                return array_intersect_key($left, $this->evaluate($node[2], $left));
            case 'or':
                $left = $this->evaluate($node[1], $candidates);
                return $left + $this->evaluate($node[2], array_diff_key($candidates, $left));
            case 'not':
                return array_diff_key($candidates, $this->evaluate($node[1], $candidates));
        }
        [, $location, $query] = $node;
        if ($location === 'search') {
            $name = str_starts_with($query, '=') ? substr($query, 1) : $query;
            $key = mb_strtolower($name);
            if (isset($this->running[$key])) {
                throw new SearchException('The saved search "' . $name . '" refers to itself');
            }
            $saved = $this->prefs['saved_searches'][$name] ?? null;
            if (!is_string($saved)) {
                throw new SearchException('There is no saved search "' . $name . '"');
            }
            $this->running[$key] = true;
            try {
                return $this->run($saved, $candidates);
            } finally {
                unset($this->running[$key]);
            }
        }
        return $this->matches($location, $query, $candidates, true);
    }

    /** @return array<int,true> */
    private function inVirtualLibrary(string $name): array {
        if (isset($this->virtualCache[$name])) {
            return $this->virtualCache[$name];
        }
        $query = $this->prefs['virtual_libraries'][$name] ?? null;
        if (!is_string($query) || $query === '') {
            throw new SearchException('There is no virtual library "' . $name . '"');
        }
        if (isset($this->virtualRunning[$name])) {
            throw new SearchException('The virtual library "' . $name . '" refers to itself');
        }
        $this->virtualRunning[$name] = true;
        $running = $this->running;
        try {
            $this->running = [];
            return $this->virtualCache[$name] = $this->run($query, $this->all);
        } finally {
            $this->running = $running;
            unset($this->virtualRunning[$name]);
        }
    }

    /**
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function matches(string $location, string $query, array $candidates, bool $recursion): array {
        if ($candidates === [] || trim($query) === '' || !isset($this->locations[$location])) {
            return [];
        }
        if ($location === 'vl') {
            return array_intersect_key($candidates, $this->inVirtualLibrary($query));
        }
        if (isset(self::UNSUPPORTED[$location])) {
            throw new SearchException('It uses ' . self::UNSUPPORTED[$location] . ', which only Calibre itself can search');
        }
        if (strlen($location) > 2 && $location[0] === '@' && isset($this->grouped[substr($location, 1)])) {
            $location = substr($location, 1);
        }
        $asked = $location;
        $location = self::ALIASES[$location] ?? $location;
        if (isset($this->grouped[$location])) {
            if (!$recursion) {
                throw new SearchException('The grouped search term "' . $location . '" refers to another one');
            }
            $invert = mb_strtolower($query) === 'false';
            $query = $invert ? 'true' : $query;
            $found = [];
            $left = $candidates;
            foreach ($this->grouped[$location] as $part) {
                $m = $this->matches(self::ALIASES[$part] ?? $part, $query, $left, false);
                $found += $m;
                $left = array_diff_key($left, $m);
                if ($left === []) {
                    break;
                }
            }
            return $invert ? array_diff_key($this->all, $found) : $found;
        }
        $field = $this->fields[$location] ?? null;
        if ($field !== null) {
            if ($field['kind'] === 'date') {
                return $this->dateSearch(mb_strtolower($query), $location, $candidates);
            }
            if ($field['kind'] === 'number') {
                $type = $field['type'] === 'rating' && ($field['half'] ?? false) ? 'half-rating' : $field['type'];
                return $this->numberSearch(mb_strtolower($query), $location, $type, $candidates, $field['many'] && $location !== 'id');
            }
            if ($field['multiple'] && strlen($query) > 1 && $query[0] === '#' && str_contains('=<>!', $query[1])) {
                return $this->countSearch(mb_strtolower(substr($query, 1)), $location, $candidates);
            }
            if ($field['kind'] === 'bool') {
                return $this->boolSearch(mb_strtolower($query), $location, $candidates);
            }
            if ($field['kind'] === 'pairs') {
                return $this->pairSearch($asked === 'isbn' ? '=isbn:' . $query : $query, $candidates);
            }
        }
        if (strlen($location) >= 2 && $location[0] === '@') {
            return $this->categorySearch(substr($location, 1), mb_strtolower($query), $candidates);
        }
        return $this->textSearch($location, $query, $candidates);
    }

    // ----------------------------------------------------------------- text

    /**
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function textSearch(string $location, string $query, array $candidates): array {
        [$kind, $query] = self::matchKind($query);
        if ($location === 'all') {
            $locations = [];
            foreach ($this->fields as $name => $field) {
                if (!in_array($name, self::NOT_IN_ALL, true)) {
                    $locations[] = $name;
                }
            }
        } else {
            $locations = [$location];
        }
        $rating = is_numeric($query) ? (int)(float)$query * 2 : null;
        $int = is_numeric($query) ? (int)(float)$query : null;
        $float = is_numeric($query) ? (float)$query : null;
        $found = [];
        foreach ($locations as $name) {
            $field = $this->fields[$name] ?? null;
            if ($field === null) {
                continue;
            }
            $left = array_diff_key($candidates, $found);
            if ($left === []) {
                break;
            }
            $q = $query;
            if ($name === 'languages') {
                $q = Languages::toCalibre($query) ?? $query;
            }
            if ($kind === self::CONTAINS && in_array(mb_strtolower($q), ['true', 'false'], true)) {
                $has = [];
                foreach ($left as $id => $_) {
                    foreach ($this->values($name, $id) as $v) {
                        if (self::truthy($v)) {
                            $has[$id] = true;
                            break;
                        }
                    }
                }
                $found += mb_strtolower($q) === 'true' ? $has : array_diff_key($left, $has);
                continue;
            }
            $type = $field['type'];
            if ($type === 'rating' || $type === 'float' || $type === 'int') {
                $wanted = $type === 'rating' ? $rating : ($type === 'int' ? $int : $float);
                if ($wanted === null) {
                    continue;
                }
                foreach ($left as $id => $_) {
                    foreach ($this->values($name, $id) as $v) {
                        if ($v !== null && !is_bool($v) && (float)$v == $wanted) {
                            $found[$id] = true;
                        } elseif (is_bool($v) && (int)$v === $wanted) {
                            $found[$id] = true;
                        }
                    }
                }
                continue;
            }
            if (!in_array($type, ['text', 'comments', 'series', 'enumeration'], true)) {
                continue;
            }
            foreach ($left as $id => $_) {
                $values = [];
                foreach ($this->values($name, $id) as $v) {
                    if (is_array($v)) {
                        // Identifiers: their types
                        array_push($values, ...array_map('strval', array_keys($v)));
                    } elseif ($v !== null) {
                        $values[] = (string)$v;
                    }
                }
                if ($values !== [] && self::match($q, $values, $kind)) {
                    $found[$id] = true;
                }
            }
        }
        return $found;
    }

    /** @return array{0: int, 1: string} */
    private static function matchKind(string $query): array {
        $kind = self::CONTAINS;
        if (mb_strlen($query) > 1) {
            $first = $query[0];
            if ($first === '\\') {
                $query = substr($query, 1);
            } elseif ($first === '=') {
                $kind = self::EQUALS;
                $query = substr($query, 1);
            } elseif ($first === '~') {
                $kind = self::REGEXP;
                $query = substr($query, 1);
            } elseif ($first === '^') {
                $kind = self::ACCENT;
                $query = substr($query, 1);
            }
        }
        // Regular expressions keep their case: \S is not \s
        return [$kind, $kind === self::REGEXP ? $query : mb_strtolower($query)];
    }

    /** @param list<string> $values */
    private static function match(string $query, array $values, int $kind): bool {
        $inner = false;
        $part = '';
        if (str_starts_with($query, '..')) {
            $query = substr($query, 1);
            $part = substr($query, 1);
            $inner = true;
        }
        if ($kind === self::CONTAINS) {
            $q = self::fold($query, true);
            foreach ($values as $value) {
                if ($q === '' || str_contains(self::fold($value, true), $q)) {
                    return true;
                }
            }
            return false;
        }
        foreach ($values as $value) {
            $t = mb_strtolower($value);
            if ($kind === self::EQUALS) {
                if ($inner) {
                    if ($query === $t || in_array($part, array_filter(array_map('trim', explode('.', $t)), static fn (string $s): bool => $s !== ''), true)) {
                        return true;
                    }
                } elseif ($query !== '' && $query[0] === '.') {
                    $prefix = substr($query, 1);
                    if (str_starts_with($t, $prefix) && (strlen($t) === strlen($prefix) || $t[strlen($prefix)] === '.')) {
                        return true;
                    }
                } elseif ($query === $t) {
                    return true;
                }
            } elseif ($kind === self::REGEXP) {
                $result = @preg_match('/' . str_replace('/', '\/', $query) . '/iu', $value);
                if ($result === false) {
                    throw new SearchException('Invalid regular expression: ' . $query);
                }
                if ($result === 1) {
                    return true;
                }
            } elseif ($kind === self::ACCENT) {
                if (str_contains(self::fold($value, false), self::fold($query, false))) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * What Calibre compares when it looks for a part of a text: no case, no accents,
     * and without spaces and punctuation unless $keepPunctuation is false.
     */
    public static function fold(string $text, bool $withoutPunctuation): string {
        if (preg_match('/[^\x00-\x7f]/', $text) === 1) {
            if (class_exists(\Normalizer::class)) {
                $text = \Normalizer::normalize($text, \Normalizer::FORM_KD) ?: $text;
            }
            $text = (string)preg_replace('/\p{Mn}+/u', '', $text);
            $text = strtr(mb_strtolower($text), ['ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'ł' => 'l', 'đ' => 'd', 'ð' => 'd']);
        } else {
            $text = strtolower($text);
        }
        return $withoutPunctuation ? (string)preg_replace('/[\p{P}\p{Z}\p{Cc}\p{Cf}]+/u', '', $text) : $text;
    }

    private static function truthy(mixed $v): bool {
        if (is_string($v)) {
            return trim($v) !== '';
        }
        if (is_array($v)) {
            return $v !== [];
        }
        return (bool)$v;
    }

    // ---------------------------------------------------------------- values

    /**
     * What Calibre goes through for a book: one value, possibly null, for fields with one value
     * per book; nothing for books without values in fields kept in tables of their own.
     *
     * @return list<mixed>
     */
    private function values(string $field, int $id): array {
        $book = $this->books[$id];
        if ($field[0] === '#') {
            $label = substr($field, 1);
            if (isset($this->fields[$field]['index'])) {
                return [$book['custom_index'][$this->fields[$field]['index']] ?? null];
            }
            $values = $book['custom'][$label] ?? [];
            if ($this->fields[$field]['many']) {
                return $values;
            }
            return [$values[0] ?? null];
        }
        $value = $book[$field] ?? null;
        if (self::FIELDS[$field]['many']) {
            if ($field === 'identifiers') {
                return $value ? [$value] : [];
            }
            if (is_array($value)) {
                return $value;
            }
            return $value === null ? [] : [$value];
        }
        return [$value];
    }

    // --------------------------------------------------------------- numbers

    /**
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function numberSearch(string $query, string $field, string $type, array $candidates, bool $many): array {
        if ($query === '') {
            return [];
        }
        if ($many && ($query === 'true' || $query === 'false')) {
            $found = [];
            foreach ($candidates as $id => $_) {
                foreach ($this->values($field, $id) as $v) {
                    if ($type !== 'rating' || ($v !== null && $v > 0)) {
                        $found[$id] = true;
                    }
                }
            }
            return $query === 'true' ? $found : array_diff_key($candidates, $found);
        }
        $adjust = static fn ($x) => $x;
        $q = 0.0;
        if ($query === 'false') {
            $test = $field === 'cover' ? static fn ($x): bool => !$x : static fn ($x): bool => $x === null;
        } elseif ($query === 'true') {
            $test = $field === 'cover' ? static fn ($x): bool => (bool)$x : static fn ($x): bool => $x !== null;
        } else {
            $op = '=';
            foreach (['!=', '>=', '<=', '=', '>', '<'] as $candidate) {
                if (str_starts_with($query, $candidate)) {
                    $op = $candidate;
                    $query = substr($query, strlen($candidate));
                    break;
                }
            }
            $test = match ($op) {
                '!=' => static fn ($x, $y): bool => $x != $y,
                '>=' => static fn ($x, $y): bool => $x >= $y,
                '<=' => static fn ($x, $y): bool => $x <= $y,
                '>' => static fn ($x, $y): bool => $x > $y,
                '<' => static fn ($x, $y): bool => $x < $y,
                default => static fn ($x, $y): bool => $x == $y,
            };
            if ($type === 'rating') {
                $adjust = static fn ($x) => intdiv((int)$x, 2);
            }
            $mult = 1.0;
            if (strlen($query) > 1) {
                $mult = ['k' => 1024.0, 'm' => 1024.0 ** 2, 'g' => 1024.0 ** 3][strtolower(substr($query, -1))] ?? 1.0;
                if ($mult !== 1.0) {
                    $query = substr($query, 0, -1);
                }
            }
            $isFloat = in_array($type, ['float', 'half-rating'], true);
            if (!is_numeric(trim($query)) || (!$isFloat && preg_match('/^\s*[+-]?\d+\s*$/', $query) !== 1)) {
                throw new SearchException('Not a number: ' . $query);
            }
            $q = ($isFloat ? (float)$query : (int)$query) * $mult;
            if ($type === 'half-rating') {
                $q = (int)round($q * 2);
            }
        }
        $isFalse = $query === 'false';
        $found = [];
        foreach ($candidates as $id => $_) {
            foreach ($this->values($field, $id) as $v) {
                if ($v === null) {
                    if ($isFalse) {
                        $found[$id] = true;
                    }
                    continue;
                }
                $v = is_bool($v) ? (int)$v : ($type === 'float' || $type === 'half-rating' ? (float)$v : (int)$v);
                if ($v) {
                    $v = $adjust($v);
                }
                if ($test($v, $q)) {
                    $found[$id] = true;
                }
            }
        }
        return $found;
    }

    /**
     * tags:#>2 and the like: the number of values
     *
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function countSearch(string $query, string $field, array $candidates): array {
        $op = '=';
        foreach (['!=', '>=', '<=', '=', '>', '<'] as $candidate) {
            if (str_starts_with($query, $candidate)) {
                $op = $candidate;
                $query = substr($query, strlen($candidate));
                break;
            }
        }
        if (preg_match('/^\s*[+-]?\d+\s*$/', $query) !== 1) {
            throw new SearchException('Not a number: ' . $query);
        }
        $q = (int)$query;
        $found = [];
        foreach ($candidates as $id => $_) {
            $values = $this->values($field, $id);
            $n = $field === 'identifiers' ? count($values[0] ?? []) : count(array_filter($values, static fn ($v): bool => $v !== null && $v !== ''));
            $ok = match ($op) {
                '!=' => $n !== $q, '>=' => $n >= $q, '<=' => $n <= $q, '>' => $n > $q, '<' => $n < $q, default => $n === $q,
            };
            if ($ok) {
                $found[$id] = true;
            }
        }
        return $found;
    }

    // ----------------------------------------------------------------- dates

    /**
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function dateSearch(string $query, string $field, array $candidates): array {
        if (strlen($query) < 2) {
            return [];
        }
        if ($query === 'true' || $query === 'false') {
            $found = [];
            foreach ($candidates as $id => $_) {
                $date = $this->date($this->values($field, $id)[0] ?? null);
                if (($date !== null) === ($query === 'true')) {
                    $found[$id] = true;
                }
            }
            return $found;
        }
        $op = '=';
        foreach (['!=', '>=', '<=', '=', '>', '<'] as $candidate) {
            if (str_starts_with($query, $candidate)) {
                $op = $candidate;
                $query = substr($query, strlen($candidate));
                break;
            }
        }
        $today = $this->now->setTimezone($this->timezone);
        if (in_array($query, ['_today', 'today'], true)) {
            [$wanted, $parts] = [$today, 3];
        } elseif (in_array($query, ['_yesterday', 'yesterday'], true)) {
            [$wanted, $parts] = [$today->modify('-1 day'), 3];
        } elseif (in_array($query, ['_thismonth', 'thismonth'], true)) {
            [$wanted, $parts] = [$today, 2];
        } elseif (preg_match('/^(.*?)_?daysago$/', $query, $m) === 1) {
            if (preg_match('/^\s*[+-]?\d+\s*$/', $m[1]) !== 1) {
                throw new SearchException('Not a number: ' . $m[1]);
            }
            [$wanted, $parts] = [$today->modify('-' . (int)$m[1] . ' days'), 3];
        } else {
            [$wanted, $parts] = $this->parseDate($query);
        }
        $key = static fn (\DateTimeInterface $d): array => [(int)$d->format('Y'), (int)$d->format('n'), (int)$d->format('j')];
        $q = $key($wanted);
        $compare = static function (array $d) use ($q, $parts): int {
            for ($i = 0; $i < $parts; $i++) {
                if ($d[$i] !== $q[$i]) {
                    return $d[$i] <=> $q[$i];
                }
            }
            return 0;
        };
        $found = [];
        foreach ($candidates as $id => $_) {
            $date = $this->date($this->values($field, $id)[0] ?? null, false);
            if ($date === null) {
                continue;
            }
            $c = $compare($key($date));
            $ok = match ($op) {
                '!=' => $c !== 0, '>=' => $c >= 0, '<=' => $c <= 0, '>' => $c > 0, '<' => $c < 0, default => $c === 0,
            };
            if ($ok) {
                $found[$id] = true;
            }
        }
        return $found;
    }

    /** @return array{0: \DateTimeImmutable, 1: int} the date and how many of year, month and day were given */
    private function parseDate(string $query): array {
        $parts = str_contains($query, '-') ? substr_count($query, '-') + 1 : substr_count($query, '/') + 1;
        if (preg_match('/^(\d{4})(?:[-\/](\d{1,2})(?:[-\/](\d{1,2}))?)?$/', trim($query), $m) === 1) {
            $date = $this->now->setTimezone($this->timezone)->setDate((int)$m[1], isset($m[2]) ? (int)$m[2] : (int)$this->now->format('n'), isset($m[3]) ? (int)$m[3] : 15);
            return [$date, min(3, $parts)];
        }
        $time = strtotime($query);
        if ($time === false) {
            throw new SearchException('Not a date: ' . $query);
        }
        return [(new \DateTimeImmutable('@' . $time))->setTimezone($this->timezone), min(3, $parts)];
    }

    /** A date of the database in the time zone of the user; null when it is not set */
    private function date(mixed $value, bool $any = true): ?\DateTimeImmutable {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            return null;
        }
        // Calibre's "undefined" is the year 101
        if ((int)$date->format('Y') <= 101) {
            return $any ? null : $date;
        }
        return $date->setTimezone($this->timezone);
    }

    // ------------------------------------------------------------- the rest

    /**
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function boolSearch(string $query, string $field, array $candidates): array {
        if (!in_array($query, self::BOOL_VALUES, true)) {
            throw new SearchException('Not a value for a yes/no column: ' . $query);
        }
        $tristate = (bool)($this->prefs['bools_are_tristate'] ?? true);
        $found = [];
        foreach ($candidates as $id => $_) {
            $v = $this->values($field, $id)[0] ?? null;
            $v = $v === null ? null : (bool)$v;
            $ok = !$tristate
                ? ($v ? in_array($query, self::BOOL_YES, true) : in_array($query, self::BOOL_NO, true))
                : ($v === null ? in_array($query, self::BOOL_EMPTY, true) : ($v ? in_array($query, self::BOOL_YES, true) : in_array($query, self::BOOL_NO_WITH_TRUE, true)));
            if ($ok) {
                $found[$id] = true;
            }
        }
        return $found;
    }

    /**
     * identifiers:isbn:123, identifiers:=isbn:, isbn:978...
     *
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function pairSearch(string $query, array $candidates): array {
        if (str_contains($query, ':')) {
            [$key, $value] = array_map('trim', explode(':', $query, 2));
            [$keyKind, $key] = self::matchKind($key);
            [$valueKind, $value] = self::matchKind($value);
        } else {
            [$key, $keyKind] = ['', self::CONTAINS];
            [$valueKind, $value] = self::matchKind($query);
        }
        $found = [];
        if ($value === 'true' || $value === 'false') {
            foreach ($candidates as $id => $_) {
                $pairs = $this->values('identifiers', $id)[0] ?? [];
                if ($key !== '' ? (($pairs[$key] ?? '') !== '') : $pairs !== []) {
                    $found[$id] = true;
                }
            }
            return $value === 'true' ? $found : array_diff_key($candidates, $found);
        }
        foreach ($candidates as $id => $_) {
            foreach ($this->values('identifiers', $id)[0] ?? [] as $k => $v) {
                if ($key !== '' && !self::match($key, [(string)$k], $keyKind)) {
                    continue;
                }
                if ($value !== '' && !self::match($value, [(string)$v], $valueKind)) {
                    continue;
                }
                $found[$id] = true;
                break;
            }
        }
        return $found;
    }

    /**
     * The books of a user category: those with one of its items, also of the categories below it.
     *
     * @return list<int>
     */
    public function category(string $name): array {
        $found = array_keys($this->categorySearch(mb_strtolower($name), '.true', $this->all));
        sort($found);
        return $found;
    }

    /**
     * @param array<int,true> $candidates
     * @return array<int,true>
     */
    private function categorySearch(string $category, string $query, array $candidates): array {
        if (strlen($query) < 2) {
            return [];
        }
        $children = str_starts_with($query, '.');
        $found = [];
        $left = $candidates;
        foreach ($this->prefs['user_categories'] ?? [] as $name => $items) {
            $name = mb_strtolower((string)$name);
            if ($name !== $category && !($children && str_starts_with($name, $category . '.'))) {
                continue;
            }
            foreach (is_array($items) ? $items : [] as $item) {
                if (!is_array($item) || count($item) < 2) {
                    continue;
                }
                $m = $this->matches(mb_strtolower((string)$item[1]), '=' . $item[0], $left, true);
                $left = array_diff_key($left, $m);
                $found += $m;
            }
        }
        return $query === 'false' ? array_diff_key($candidates, $found) : $found;
    }
}
