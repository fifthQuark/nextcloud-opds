<?php

declare(strict_types=1);

namespace OCA\Opds\Service;

use OCA\Opds\Db\Book;
use OCA\Opds\Db\BookRepository;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\ISecureRandom;

/**
 * Shelves are lists of books that users put together themselves, in their own order.
 * A shelf remembers each book by its key in the index and by one of its files, whose id
 * stays the same when the file is renamed or moved; the key of a book that is not a part
 * of a Calibre library changes then. A book that is not in the library any more stays on
 * the shelf, unseen, and comes back with its file (from the trash bin, for example).
 *
 * A shelf with a token can be read by anyone who knows it, without signing in.
 */
class Shelves {
    public const TABLE = 'opds_shelves';
    public const BOOKS = 'opds_shelf_books';
    public const MAX_BOOKS = 500;
    public const MAX_NAME = 255;

    public function __construct(
        private IDBConnection $db,
        private BookRepository $repository,
        private ISecureRandom $random,
        private ITimeFactory $time,
    ) {
    }

    /** @return list<array{id: int, name: string, token: ?string, updated: int}> in natural order of their names */
    public function all(string $uid): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'name', 'token', 'updated')->from(self::TABLE)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
        $result = $qb->executeQuery();
        $shelves = [];
        while ($row = $result->fetch()) {
            $shelves[] = self::shelf($row);
        }
        $result->closeCursor();
        usort($shelves, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);
        return $shelves;
    }

    /** @return array{id: int, name: string, token: ?string, updated: int}|null */
    public function find(string $uid, int $id): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'name', 'token', 'updated')->from(self::TABLE)
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row ? self::shelf($row) : null;
    }

    /** @return array{id: int, name: string, token: ?string, updated: int, uid: string}|null */
    public function findByToken(string $token): ?array {
        if (strlen($token) < 32) {
            return null;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'name', 'token', 'updated', 'user_id')->from(self::TABLE)
            ->where($qb->expr()->eq('token', $qb->createNamedParameter($token)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        // Databases may compare without regard to case
        if (!$row || !hash_equals((string)$row['token'], $token)) {
            return null;
        }
        return self::shelf($row) + ['uid' => (string)$row['user_id']];
    }

    /** @return array{id: int, name: string, token: ?string, updated: int} */
    public function create(string $uid, string $name): array {
        $name = $this->checkName($uid, $name, 0);
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::TABLE)->values([
            'user_id' => $qb->createNamedParameter($uid),
            'name' => $qb->createNamedParameter($name),
            'updated' => $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT),
        ])->executeStatement();
        return ['id' => $qb->getLastInsertId(), 'name' => $name, 'token' => null, 'updated' => $this->time->getTime()];
    }

    public function rename(string $uid, int $id, string $name): string {
        $name = $this->checkName($uid, $name, $id);
        $this->change($uid, $id, ['name' => $name]);
        return $name;
    }

    public function delete(string $uid, int $id): void {
        if ($this->find($uid, $id) === null) {
            return;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::BOOKS)->where($qb->expr()->eq('shelf_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::TABLE)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    public function deleteAll(string $uid): void {
        foreach ($this->all($uid) as $shelf) {
            $this->delete($uid, $shelf['id']);
        }
    }

    /**
     * Turns the link that needs no sign-in on or off. A new token makes the old link stop working.
     *
     * @return ?string the token
     */
    public function share(string $uid, int $id, bool $public, bool $renew = false): ?string {
        $shelf = $this->find($uid, $id);
        if ($shelf === null) {
            return null;
        }
        $token = !$public ? null : ($shelf['token'] !== null && !$renew ? $shelf['token'] : $this->random->generate(32, ISecureRandom::CHAR_ALPHANUMERIC));
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::TABLE)
            ->set('token', $qb->createNamedParameter($token, $token === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return $token;
    }

    /**
     * The books on a shelf, in its order, without those that are not in the library.
     *
     * @return list<non-empty-list<Book>> the files of each book, the preferred format first
     */
    public function books(string $uid, int $id): array {
        return array_values(array_map(static fn (array $item): array => $item['books'], $this->items($uid, $id)));
    }

    /**
     * Puts books at the end of a shelf. Books that are on it already stay where they are.
     *
     * @param list<int> $fileIds a file of each book
     * @return int the number of books that were put on the shelf
     */
    public function add(string $uid, int $id, array $fileIds): int {
        if ($this->find($uid, $id) === null) {
            throw new \InvalidArgumentException('This shelf does not exist any more');
        }
        $items = $this->items($uid, $id, true);
        $there = [];
        $last = -1;
        foreach ($items as $item) {
            $there[$item['work']] = true;
            $last = max($last, $item['position']);
        }
        $added = 0;
        foreach (array_unique($fileIds) as $fileId) {
            $book = $this->repository->findByFileId($uid, $fileId);
            if ($book === null || isset($there[$book->work()])) {
                continue;
            }
            if (count($there) >= self::MAX_BOOKS) {
                throw new \InvalidArgumentException('A shelf can hold ' . self::MAX_BOOKS . ' books');
            }
            $there[$book->work()] = true;
            $qb = $this->db->getQueryBuilder();
            $qb->insert(self::BOOKS)->values([
                'shelf_id' => $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT),
                'work' => $qb->createNamedParameter($book->work()),
                'file_id' => $qb->createNamedParameter($book->fileId, IQueryBuilder::PARAM_INT),
                'position' => $qb->createNamedParameter(++$last, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $added++;
        }
        if ($added > 0) {
            $this->change($uid, $id, []);
        }
        return $added;
    }

    /**
     * Takes books off a shelf.
     *
     * @param list<int> $fileIds a file of each book
     */
    public function remove(string $uid, int $id, array $fileIds): int {
        $gone = [];
        foreach ($this->items($uid, $id, true) as $rowId => $item) {
            if ($this->matches($item, $fileIds)) {
                $gone[] = $rowId;
            }
        }
        if ($gone !== []) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete(self::BOOKS)
                ->where($qb->expr()->eq('shelf_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->in('id', $qb->createNamedParameter($gone, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
            $this->change($uid, $id, []);
        }
        return count($gone);
    }

    /**
     * Puts the books of a shelf in this order. Books that are not given (also those that are not in the
     * library at the moment) follow, in the order they had.
     *
     * @param list<int> $fileIds a file of each book
     */
    public function order(string $uid, int $id, array $fileIds): void {
        $items = $this->items($uid, $id, true);
        $first = [];
        foreach ($fileIds as $fileId) {
            foreach ($items as $rowId => $item) {
                if (!isset($first[$rowId]) && $this->matches($item, [$fileId])) {
                    $first[$rowId] = true;
                    break;
                }
            }
        }
        $order = [...array_keys($first), ...array_diff(array_keys($items), array_keys($first))];
        $this->db->beginTransaction();
        try {
            foreach ($order as $position => $rowId) {
                if ($items[$rowId]['position'] === $position) {
                    continue;
                }
                $qb = $this->db->getQueryBuilder();
                $qb->update(self::BOOKS)
                    ->set('position', $qb->createNamedParameter($position, IQueryBuilder::PARAM_INT))
                    ->where($qb->expr()->eq('id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->change($uid, $id, []);
    }

    /** @return list<int> ids of the shelves that hold this book */
    public function shelvesOf(string $uid, Book $book): array {
        $ids = [];
        foreach ($this->all($uid) as $shelf) {
            foreach ($this->items($uid, $shelf['id']) as $item) {
                if ($item['work'] === $book->work()) {
                    $ids[] = $shelf['id'];
                    break;
                }
            }
        }
        return $ids;
    }

    /**
     * The books of a shelf as stored, each with what the index knows about it. Fixes the key of a
     * book whose file was renamed or moved.
     *
     * @param bool $all also books that are not in the library at the moment
     * @return array<int,array{work: string, fileId: int, position: int, books: list<Book>}> by id of the row, in the order of the shelf
     */
    private function items(string $uid, int $id, bool $all = false): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'work', 'file_id', 'position')->from(self::BOOKS)
            ->where($qb->expr()->eq('shelf_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->orderBy('position', 'ASC')->addOrderBy('id', 'ASC');
        $result = $qb->executeQuery();
        $items = [];
        while ($row = $result->fetch()) {
            $items[(int)$row['id']] = ['work' => (string)$row['work'], 'fileId' => (int)$row['file_id'], 'position' => (int)$row['position'], 'books' => []];
        }
        $result->closeCursor();
        if ($items === []) {
            return [];
        }

        $works = $this->repository->findWorks($uid, array_values(array_unique(array_column($items, 'work'))));
        $lost = array_filter($items, static fn (array $item): bool => !isset($works[$item['work']]));
        if ($lost !== []) {
            $moved = $this->workOfFiles($uid, array_column($lost, 'fileId'));
            foreach ($lost as $rowId => $item) {
                $work = $moved[$item['fileId']] ?? null;
                if ($work === null) {
                    continue;
                }
                $items[$rowId]['work'] = $work;
                $qb = $this->db->getQueryBuilder();
                $qb->update(self::BOOKS)->set('work', $qb->createNamedParameter($work))
                    ->where($qb->expr()->eq('id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
            $works += $this->repository->findWorks($uid, array_values(array_unique($moved)));
        }

        $seen = [];
        foreach ($items as $rowId => &$item) {
            $item['books'] = $works[$item['work']] ?? [];
            if ($item['books'] !== [] && isset($seen[$item['work']])) {
                // Two entries became one book
                $item['books'] = [];
            }
            $seen[$item['work']] = true;
        }
        unset($item);
        return $all ? $items : array_filter($items, static fn (array $item): bool => $item['books'] !== []);
    }

    /**
     * @param list<int> $fileIds
     * @return array<int,string> file id => key of its book
     */
    private function workOfFiles(string $uid, array $fileIds): array {
        $map = [];
        foreach (array_chunk(array_values(array_unique($fileIds)), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('file_id', 'work')->from(BookRepository::TABLE)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->andWhere($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                if ((string)$row['work'] !== '') {
                    $map[(int)$row['file_id']] = (string)$row['work'];
                }
            }
            $result->closeCursor();
        }
        return $map;
    }

    /**
     * @param array{fileId: int, books: list<Book>} $item
     * @param list<int> $fileIds
     */
    private function matches(array $item, array $fileIds): bool {
        if (in_array($item['fileId'], $fileIds, true)) {
            return true;
        }
        foreach ($item['books'] as $book) {
            if (in_array($book->fileId, $fileIds, true)) {
                return true;
            }
        }
        return false;
    }

    private function checkName(string $uid, string $name, int $id): string {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('A shelf needs a name');
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new \InvalidArgumentException('The name is too long');
        }
        foreach ($this->all($uid) as $shelf) {
            if ($shelf['id'] !== $id && mb_strtolower($shelf['name']) === mb_strtolower($name)) {
                throw new \InvalidArgumentException('There is a shelf with this name already');
            }
        }
        return $name;
    }

    /** @param array<string,string> $values */
    private function change(string $uid, int $id, array $values): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::TABLE)->set('updated', $qb->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT));
        foreach ($values as $column => $value) {
            $qb->set($column, $qb->createNamedParameter($value));
        }
        $qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
            ->executeStatement();
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id: int, name: string, token: ?string, updated: int}
     */
    private static function shelf(array $row): array {
        return [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'token' => $row['token'] !== null && $row['token'] !== '' ? (string)$row['token'] : null,
            'updated' => (int)$row['updated'],
        ];
    }
}
