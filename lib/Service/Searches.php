<?php

declare(strict_types=1);

namespace OCA\Opds\Service;

use OCA\Opds\Calibre\CalibreReader;
use OCA\Opds\Calibre\Sqlite;
use OCA\Opds\Db\BookRepository;
use OCP\Files\Folder;

/**
 * The virtual libraries and saved searches of the user's Calibre libraries. Which books they find
 * is kept in the index as terms of the kinds "virtual" and "saved"; here is what they are and
 * why one cannot be shown.
 */
class Searches {
    public const KINDS = ['virtual' => 'Virtual libraries', 'saved' => 'Saved searches'];

    public function __construct(
        private Config $config,
        private BookRepository $repository,
    ) {
    }

    /**
     * Runs the searches of every library after a scan and remembers them.
     *
     * @param list<CalibreReader> $readers
     * @param bool $partial a library could not be read: keep what is known about it
     * @return bool whether the searches or the books they find changed
     */
    public function update(string $uid, array $readers, bool $partial): bool {
        $old = $this->stored($uid);
        $new = ['virtual' => [], 'saved' => []];
        $changed = false;
        foreach ($readers as $reader) {
            $found = $reader->searches();
            $changed = $this->sync($uid, $reader->library, $reader->ids(), $found) || $changed;
            foreach ($found as $kind => $list) {
                foreach ($list as $name => $entry) {
                    // The first library with this name wins
                    $new[$kind][$name] ??= ['query' => $entry['query'], 'error' => $entry['error']];
                }
            }
        }
        if ($partial) {
            // Those of a library that could not be read stay until it can
            foreach ($old as $kind => $list) {
                foreach ($list as $name => $entry) {
                    $new[$kind][$name] ??= $entry;
                }
            }
        }
        if ($new !== $old) {
            $this->config->setUserValueRaw($uid, 'calibre_searches', json_encode($new, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            $changed = true;
        }
        return $changed;
    }

    /**
     * Brings the index up to date after books of one library changed.
     *
     * @param list<int> $ids all books of the library
     * @param array{virtual: array<string,array{query: string, ids: list<int>, error: string}>, saved: array<string,array{query: string, ids: list<int>, error: string}>} $found
     */
    public function sync(string $uid, Folder $library, array $ids, array $found): bool {
        $wanted = [];
        foreach ($found as $kind => $list) {
            foreach ($list as $name => $entry) {
                foreach ($entry['ids'] as $id) {
                    $wanted[CalibreReader::workOf($library, $id)][] = [$kind, (string)$name];
                }
            }
        }
        $works = array_map(static fn (int $id): string => CalibreReader::workOf($library, $id), $ids);
        return $this->repository->syncSearches($uid, $works, $wanted);
    }

    /**
     * Names of one kind, with why each cannot be shown ('' when it can).
     *
     * @return array<string,string>
     */
    public function names(string $uid, string $kind): array {
        if (!isset(self::KINDS[$kind]) || !$this->config->isCalibreEnabled($uid) || !Sqlite::available()) {
            return [];
        }
        $out = [];
        foreach ($this->stored($uid)[$kind] as $name => $entry) {
            $out[(string)$name] = $entry['error'];
        }
        uksort($out, 'strnatcasecmp');
        return $out;
    }

    public function query(string $uid, string $kind, string $name): ?string {
        return $this->stored($uid)[$kind][$name]['query'] ?? null;
    }

    /** @return array{virtual: array<string,array{query: string, error: string}>, saved: array<string,array{query: string, error: string}>} */
    private function stored(string $uid): array {
        $data = json_decode($this->config->getUserValueRaw($uid, 'calibre_searches'), true);
        $out = ['virtual' => [], 'saved' => []];
        foreach (array_keys($out) as $kind) {
            foreach (is_array($data[$kind] ?? null) ? $data[$kind] : [] as $name => $entry) {
                if (is_array($entry)) {
                    $out[$kind][(string)$name] = ['query' => (string)($entry['query'] ?? ''), 'error' => (string)($entry['error'] ?? '')];
                }
            }
        }
        return $out;
    }
}
