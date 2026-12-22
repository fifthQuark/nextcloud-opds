<?php

declare(strict_types=1);

namespace OCA\Opds\Controller;

use OCA\Opds\AppInfo\Application;
use OCA\Opds\Calibre\CalibreDb;
use OCA\Opds\Calibre\CalibreLibrary;
use OCA\Opds\Calibre\Languages;
use OCA\Opds\Calibre\Sqlite;
use OCA\Opds\Db\Book;
use OCA\Opds\Db\BookFilter;
use OCA\Opds\Db\BookRepository;
use OCA\Opds\Service\Columns;
use OCA\Opds\Service\Config;
use OCA\Opds\Service\LibraryScanner;
use OCA\Opds\Service\Notes;
use OCA\Opds\Service\Searches;
use OCA\Opds\Service\Shelves;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * The book browser inside Nextcloud (regular session + CSRF protected).
 */
class LibraryController extends Controller {
    private const PAGE_SIZE = 60;
    private const KINDS = ['author', 'series', 'subject', 'publisher', 'language', 'year', 'format', 'rating', 'virtual', 'saved', 'category'];
    /** Kinds of lists for custom columns start with this */
    private const COLUMN = 'column-';

    public function __construct(
        IRequest $request,
        private IUserSession $userSession,
        private IRootFolder $rootFolder,
        private IURLGenerator $urls,
        private IInitialState $initialState,
        private Config $config,
        private BookRepository $repository,
        private Columns $columns,
        private Searches $searches,
        private Shelves $shelves,
        private Notes $notes,
        private LibraryScanner $scanner,
        private CalibreLibrary $calibre,
        private LoggerInterface $logger,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse {
        $uid = $this->uid();
        Util::addScript(Application::APP_ID, 'library');
        Util::addStyle(Application::APP_ID, 'library');
        $this->initialState->provideInitialState('library', [
            'root' => $this->config->getRoot($uid),
            'total' => $this->repository->countWorks($uid),
            'newestFirst' => Config::NEWEST_FIRST,
            'sort' => $this->config->getDefaultSort($uid),
            'order' => $this->config->getDefaultOrder($uid),
            'pageSize' => self::PAGE_SIZE,
            'settingsUrl' => $this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => Application::APP_ID]),
            'calibre' => $this->config->isCalibreEnabled($uid) && Sqlite::available(),
            'languages' => Languages::names(),
        ] + $this->lists($uid));
        return new TemplateResponse(Application::APP_ID, 'library');
    }

    #[NoAdminRequired]
    public function books(
        string $sort = '', string $order = '', int $page = 1,
        string $author = '', string $subject = '', string $publisher = '', string $series = '',
        string $language = '', string $format = '', int $year = 0, string $q = '', bool $standalone = false,
        int $rating = 0, string $column = '', string $value = '',
        string $virtual = '', string $saved = '', string $scope = '', string $category = '',
    ): JSONResponse {
        $uid = $this->uid();
        $filter = $this->scoped($scope);
        $filter->virtual = $virtual !== '' ? $virtual : null;
        $filter->saved = $saved !== '' ? $saved : null;
        $filter->category = $category !== '' ? $category : null;
        $filter->author = $author !== '' ? $author : null;
        $filter->subject = $subject !== '' ? $subject : null;
        $filter->publisher = $publisher !== '' ? $publisher : null;
        $filter->series = $series !== '' ? $series : null;
        $filter->standalone = $standalone ? true : null;
        $filter->language = $language !== '' ? $language : null;
        $filter->format = $format !== '' ? $format : null;
        $filter->year = $year > 0 ? $year : null;
        $filter->query = trim($q) !== '' ? trim($q) : null;
        $filter->rating = $rating > 0 ? $rating : null;
        if ($column !== '' && $value !== '') {
            $filter->column = $column;
            $filter->value = $value;
        }
        if (!array_key_exists($sort, Config::SORTS)) {
            $sort = ($filter->series !== null || $filter->author !== null) ? 'series' : $this->config->getDefaultSort($uid);
        }
        if ($order !== 'asc' && $order !== 'desc') {
            $order = in_array($sort, Config::NEWEST_FIRST, true) ? 'desc' : $this->config->getDefaultOrder($uid);
        }
        $page = max(1, $page);
        $result = $this->repository->listWorks($uid, $filter, $sort, $order, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        return new JSONResponse([
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int)ceil($result['total'] / self::PAGE_SIZE)),
            'sort' => $sort,
            'order' => $order,
            'books' => array_map(fn (array $books): array => $this->card($books), $result['works']),
        ] + ($page === 1 ? [
            // What Calibre knows about the author, series and so on of the list
            'note' => $this->notes->forFilter($uid, $filter),
            'items' => $filter->category !== null ? $this->categoryItems($uid, $filter->category) : [],
        ] : []));
    }

    #[NoAdminRequired]
    public function browse(string $kind, string $scope = ''): JSONResponse {
        $uid = $this->uid();
        $column = str_starts_with($kind, self::COLUMN) ? $this->columns->find($uid, substr($kind, strlen(self::COLUMN))) : null;
        if ($column === null && !in_array($kind, self::KINDS, true)) {
            return new JSONResponse(['error' => 'Unknown list'], Http::STATUS_NOT_FOUND);
        }
        $rows = $this->repository->browse($uid, match (true) {
            $column !== null => '#' . $column['key'],
            $kind === 'year' => 'pubyear',
            default => $kind,
        }, $this->scoped($scope));
        $entries = array_map(fn (array $row): array => $this->entry($row, $column['type'] ?? $kind), $rows);
        if (isset(Searches::KINDS[$kind])) {
            // Also those that find nothing, or cannot be run here
            $names = $this->searches->names($uid, $kind);
            $entries = array_values(array_filter($entries, static fn (array $e): bool => isset($names[$e['value']])));
            $shown = array_flip(array_column($entries, 'value'));
            foreach ($names as $name => $error) {
                // A name such as "1984" is a number as an array key
                $name = (string)$name;
                if (!isset($shown[$name])) {
                    $entries[] = ['value' => $name, 'label' => $name, 'sort' => mb_strtolower($name), 'count' => 0, 'covers' => []];
                }
            }
            foreach ($entries as &$entry) {
                $entry['value'] = (string)$entry['value'];
                $entry['label'] = (string)$entry['label'];
                $entry['problem'] = $names[$entry['value']] ?? '';
                $entry['query'] = $this->searches->query($uid, $kind, $entry['value']) ?? '';
            }
            unset($entry);
            usort($entries, static fn (array $a, array $b): int => strnatcasecmp($a['value'], $b['value']));
        }
        return new JSONResponse([
            'entries' => $entries,
            'nested' => $column !== null ? $column['hierarchy'] : ($kind === 'subject' && $this->columns->nestedSubjects($uid)) || $kind === 'category',
        ]);
    }

    /** Series of one author and the number of books outside of any series. */
    #[NoAdminRequired]
    public function author(string $name = '', string $scope = ''): JSONResponse {
        $uid = $this->uid();
        $filter = $this->scoped($scope);
        $filter->author = $name;
        if ($name === '') {
            return new JSONResponse(['error' => 'Unknown author'], Http::STATUS_NOT_FOUND);
        }
        $series = $this->repository->browse($uid, 'series', $filter);
        $total = $this->repository->listWorks($uid, $filter, 'title', 'asc', 1, 0)['total'];
        $filter->standalone = true;
        $standalone = $this->repository->listWorks($uid, $filter, 'title', 'asc', 1, 0)['total'];
        return new JSONResponse([
            'total' => $total,
            'standalone' => $standalone,
            'series' => array_map(fn (array $row): array => $this->entry($row, 'series'), $series),
        ]);
    }

    #[NoAdminRequired]
    public function book(int $id): JSONResponse {
        $uid = $this->uid();
        $book = $this->repository->findByFileId($uid, $id);
        if ($book === null) {
            return new JSONResponse(['error' => 'This book is not in the library any more'], Http::STATUS_NOT_FOUND);
        }
        $books = $this->repository->findWorks($uid, [$book->work()])[$book->work()] ?? [$book];
        $main = $books[0];
        return new JSONResponse($this->card($books) + [
            'publisher' => $main->publisher,
            'subjects' => $main->subjects,
            'languages' => array_map(fn (string $code): array => ['code' => $code, 'name' => $this->languageName($code)], $main->allLanguages()),
            'pubdate' => $main->pubdate,
            'description' => $main->description,
            'isbn' => $main->isbn,
            'rating' => $main->rating,
            'identifiers' => array_map(static fn ($type, string $value): string => $type . ':' . $value,
                array_keys(array_diff_key($main->identifiers, ['isbn' => 1])), array_values(array_diff_key($main->identifiers, ['isbn' => 1]))),
            'columns' => array_map(static fn (array $c): array => [
                'key' => $c['key'],
                'name' => $c['name'],
                'type' => $c['type'],
                'text' => Columns::label($c['type'], $c['text']),
                'values' => in_array($c['type'], Book::BROWSABLE, true)
                    ? array_map(static fn (string $v): array => ['value' => $v, 'label' => Columns::label($c['type'], $v)], $c['values']) : [],
            ], $main->custom),
            'folder' => $main->parent,
            'added' => $main->indexedAt,
            // What Calibre knows about its authors and series
            'notes' => $this->bookNotes($uid, $main),
            'shelves' => $this->shelves->shelvesOf($uid, $main),
            'calibre' => $this->calibreInfo($uid, $main),
        ]);
    }

    // ---------------------------------------------------------------- shelves

    /** All shelves, with a few covers and the number of books of each */
    #[NoAdminRequired]
    public function shelves(): JSONResponse {
        $uid = $this->uid();
        return new JSONResponse(['shelves' => array_map(fn (array $shelf): array => $this->shelfInfo($uid, $shelf), $this->shelves->all($uid))]);
    }

    /** @param list<int> $ids books to put on the new shelf */
    #[NoAdminRequired]
    public function createShelf(string $name = '', array $ids = []): JSONResponse {
        $uid = $this->uid();
        try {
            $shelf = $this->shelves->create($uid, $name);
            $this->shelves->add($uid, $shelf['id'], array_map('intval', $ids));
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse($this->shelfInfo($uid, $shelf));
    }

    /** One shelf with its books, in its order */
    #[NoAdminRequired]
    public function shelf(int $id): JSONResponse {
        $uid = $this->uid();
        $shelf = $this->shelves->find($uid, $id);
        if ($shelf === null) {
            return $this->noShelf();
        }
        return new JSONResponse($this->shelfInfo($uid, $shelf, false) + [
            'books' => array_map(fn (array $books): array => $this->card($books), $this->shelves->books($uid, $id)),
        ]);
    }

    #[NoAdminRequired]
    public function renameShelf(int $id, string $name = ''): JSONResponse {
        $uid = $this->uid();
        if ($this->shelves->find($uid, $id) === null) {
            return $this->noShelf();
        }
        try {
            return new JSONResponse(['name' => $this->shelves->rename($uid, $id, $name)]);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    public function deleteShelf(int $id): JSONResponse {
        $this->shelves->delete($this->uid(), $id);
        return new JSONResponse(['deleted' => true]);
    }

    /** @param list<int> $ids a file of each book */
    #[NoAdminRequired]
    public function shelveBooks(int $id, array $ids = []): JSONResponse {
        $uid = $this->uid();
        try {
            $added = $this->shelves->add($uid, $id, array_map('intval', $ids));
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse(['added' => $added]);
    }

    /** @param list<int> $ids a file of each book */
    #[NoAdminRequired]
    public function unshelveBooks(int $id, array $ids = []): JSONResponse {
        $uid = $this->uid();
        if ($this->shelves->find($uid, $id) === null) {
            return $this->noShelf();
        }
        return new JSONResponse(['removed' => $this->shelves->remove($uid, $id, array_map('intval', $ids))]);
    }

    /** @param list<int> $ids a file of each book, in the new order */
    #[NoAdminRequired]
    public function orderShelf(int $id, array $ids = []): JSONResponse {
        $uid = $this->uid();
        if ($this->shelves->find($uid, $id) === null) {
            return $this->noShelf();
        }
        $this->shelves->order($uid, $id, array_map('intval', $ids));
        return new JSONResponse(['ordered' => true]);
    }

    /** Turns the link that needs no sign-in on or off, or replaces it with a new one */
    #[NoAdminRequired]
    public function shareShelf(int $id, bool $public = false, bool $renew = false): JSONResponse {
        $uid = $this->uid();
        if ($this->shelves->find($uid, $id) === null) {
            return $this->noShelf();
        }
        $token = $this->shelves->share($uid, $id, $public, $renew);
        return new JSONResponse(['link' => $token !== null ? $this->publicLink($token) : '']);
    }

    /** Looks for new and changed files unless that happened recently. */
    #[NoAdminRequired]
    public function refresh(bool $force = false): JSONResponse {
        $uid = $this->uid();
        $result = $force ? $this->scanner->scan($uid, 25) : $this->scanner->scanIfStale($uid, 25);
        if ($result === null) {
            return new JSONResponse(['changed' => false, 'complete' => true, 'error' => '']);
        }
        return new JSONResponse([
            'changed' => $result->added + $result->updated + $result->removed > 0 || $result->searchesChanged || $result->notesChanged,
            'complete' => $result->complete,
            'error' => $result->error,
            'summary' => $result->summary(),
            'total' => $this->repository->countWorks($uid),
        ] + $this->lists($uid));
    }

    // -------------------------------------------------------------- internals

    /**
     * @param non-empty-list<Book> $books the formats of one book
     * @return array<string,mixed>
     */
    private function card(array $books): array {
        $main = $books[0];
        $cover = null;
        foreach ($books as $book) {
            if ($book->hasCover) {
                $cover = $book;
                break;
            }
        }
        return [
            'id' => $main->fileId,
            'title' => $main->title,
            'authors' => $main->authors,
            'series' => $main->series,
            'seriesIndex' => $main->seriesIndex,
            'year' => $main->pubyear,
            // Read from a Calibre library
            'inCalibre' => $main->metaRev !== '',
            'thumb' => $cover !== null ? $this->coverUrl($cover, 'thumbnail') : '',
            'cover' => $cover !== null ? $this->coverUrl($cover, 'cover') : '',
            'formats' => array_map(fn (Book $b): array => [
                'id' => $b->fileId,
                'format' => str_ends_with(strtolower($b->name), '.kepub.epub') ? 'kepub' : $b->format,
                'size' => $b->size,
                'name' => $b->downloadName(),
                'file' => $b->name,
                'url' => $this->urls->linkToRoute('opds.opds.download', ['id' => $b->fileId, 'name' => $b->downloadName()]),
            ], $books),
        ];
    }

    private function coverUrl(Book $book, string $route): string {
        return $this->urls->linkToRoute('opds.opds.' . $route, ['id' => $book->fileId]) . '?v=' . $book->coverVersion();
    }

    /**
     * @param array{value: string, sort: string, count: int, covers: list<Book>} $row
     * @return array<string,mixed>
     */
    private function entry(array $row, string $kind): array {
        return [
            'value' => $row['value'],
            'label' => match ($kind) {
                'language' => $this->languageName($row['value']),
                'format' => strtoupper($row['value']),
                'rating' => Columns::label('rating', $row['value']),
                default => $row['value'],
            },
            'sort' => $row['sort'],
            'count' => $row['count'],
            'covers' => array_map(fn (Book $b): string => $this->coverUrl($b, 'thumbnail'), $row['covers']),
        ];
    }

    /**
     * What depends on the books that are there.
     *
     * @return array<string,mixed>
     */
    private function lists(string $uid): array {
        return [
            'searches' => array_map(fn (string $kind): array => $this->searches->names($uid, $kind), array_combine(array_keys(Searches::KINDS), array_keys(Searches::KINDS))),
            'sorts' => $this->columns->sorts($uid),
            'rated' => $this->repository->hasRatings($uid),
            'columns' => array_map(static fn (array $c): array => ['kind' => self::COLUMN . $c['key'], 'key' => $c['key'], 'name' => $c['name'], 'type' => $c['type']], $this->columns->browsable($uid)),
        ];
    }

    /**
     * @param array{id: int, name: string, token: ?string, updated: int} $shelf
     * @return array<string,mixed>
     */
    private function shelfInfo(string $uid, array $shelf, bool $covers = true): array {
        $info = [
            'id' => $shelf['id'],
            'name' => $shelf['name'],
            'link' => $shelf['token'] !== null ? $this->publicLink($shelf['token']) : '',
            'opds' => $this->urls->linkToRouteAbsolute('opds.opds.shelf', ['id' => $shelf['id']]),
        ];
        if ($covers) {
            $books = $this->shelves->books($uid, $shelf['id']);
            $info['count'] = count($books);
            $info['covers'] = [];
            foreach ($books as $formats) {
                foreach ($formats as $book) {
                    if ($book->hasCover) {
                        $info['covers'][] = $this->coverUrl($book, 'thumbnail');
                        break;
                    }
                }
                if (count($info['covers']) === 3) {
                    break;
                }
            }
        }
        return $info;
    }

    private function publicLink(string $token): string {
        return $this->urls->linkToRouteAbsolute('opds.opds.publicShelf', ['token' => $token]);
    }

    private function noShelf(): JSONResponse {
        return new JSONResponse(['error' => 'This shelf does not exist any more'], Http::STATUS_NOT_FOUND);
    }

    /**
     * What a user category holds, each with the list of its books when there is one.
     *
     * @return list<array{kind: string, label: string, value: string, params: array<string,string>|null}>
     */
    private function categoryItems(string $uid, string $name): array {
        $out = [];
        foreach ($this->searches->items($uid, $name) as [$value, $field]) {
            $field = mb_strtolower($field);
            $column = str_starts_with($field, '#') ? $this->columns->find($uid, Book::columnKey(substr($field, 1))) : null;
            [$kind, $label, $params] = match (true) {
                $field === 'authors' => ['Author', $value, ['author' => $value]],
                $field === 'tags' => ['Genre', $value, ['subject' => $value]],
                $field === 'series' => ['Series', $value, ['series' => $value]],
                $field === 'publisher' => ['Publisher', $value, ['publisher' => $value]],
                $field === 'languages' => ['Language', $this->languageName(Languages::fromCalibre($value)), ['language' => Languages::fromCalibre($value)]],
                $column !== null => [$column['name'], Columns::label($column['type'], $value), ['column' => $column['key'], 'value' => $value]],
                default => [ucfirst(ltrim($field, '#')), $value, null],
            };
            $out[] = ['kind' => $kind, 'label' => $label, 'value' => $value, 'params' => $params];
        }
        return $out;
    }

    /** @return list<array{kind: string, name: string, text: string}> */
    private function bookNotes(string $uid, Book $book): array {
        $out = [];
        foreach ($this->notes->find($uid, 'author', $book->authors) as $name => $text) {
            $out[] = ['kind' => 'author', 'name' => (string)$name, 'text' => $text];
        }
        if ($book->series !== '' && ($text = $this->notes->get($uid, 'series', $book->series)) !== '') {
            $out[] = ['kind' => 'series', 'name' => $book->series, 'text' => $text];
        }
        return $out;
    }

    /** A filter limited to the virtual library chosen in the book browser */
    private function scoped(string $scope): BookFilter {
        $filter = new BookFilter();
        $filter->scope = $scope !== '' ? $scope : null;
        return $filter;
    }

    private function languageName(string $code): string {
        if ($code === '') {
            return '';
        }
        $calibre = Languages::toCalibre($code);
        if ($calibre === null) {
            return $code;
        }
        // "en" and "en-GB" are separate entries and must not look the same
        return Languages::name($calibre) . (str_contains($code, '-') ? ' (' . $code . ')' : '');
    }

    /** @return array<string,mixed>|null null when the book is not part of a Calibre library */
    private function calibreInfo(string $uid, Book $book): ?array {
        if (!$this->config->isCalibreEnabled($uid) || !Sqlite::available()) {
            return null;
        }
        try {
            $file = $this->rootFolder->getUserFolder($uid)->get($book->path);
            $library = $file instanceof File ? $this->calibre->findFor($uid, $file) : null;
            if ($library === null) {
                return null;
            }
            return $this->calibre->read($uid, $library, function (CalibreDb $db) use ($uid, $library, $file): ?array {
                $id = $db->filePaths()[CalibreDb::pathKey($this->calibre->inLibrary($library, $file))] ?? 0;
                $record = $id > 0 ? $db->get($id) : null;
                if ($record === null) {
                    return null;
                }
                return [
                    'id' => $id,
                    'library' => $this->calibre->relative($uid, $library),
                    'readOnly' => $this->calibre->readOnlyReason($library, $db),
                    'formatted' => $record['comments'] !== '' && preg_match('/<(?!\/?(p|br|div)\b)[a-z]/i', $record['comments']) === 1,
                    'comments' => \OCA\Opds\Metadata\Text::plain($record['comments'], 100000),
                    'languageNames' => array_map(static fn (string $c): string => Languages::name($c), $record['languages']),
                    'formats' => array_keys($record['formats']),
                    'trash' => $this->calibre->trashKind($library, $db),
                ] + array_intersect_key($record, array_flip(['rev', 'title', 'sort', 'authors', 'author_sort', 'series', 'series_index', 'tags', 'publisher', 'pubdate', 'rating', 'identifiers', 'has_cover', 'path', 'fields']));
            });
        } catch (\Throwable $e) {
            $this->logger->warning('OPDS: cannot read the Calibre record of ' . $book->path . ': ' . $e->getMessage(), ['app' => Application::APP_ID]);
            return null;
        }
    }

    private function uid(): string {
        $user = $this->userSession->getUser();
        if ($user === null) {
            throw new \RuntimeException('Not logged in');
        }
        return $user->getUID();
    }
}
