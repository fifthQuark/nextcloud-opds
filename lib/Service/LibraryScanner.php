<?php

declare(strict_types=1);

namespace OCA\Opds\Service;

use OCA\Opds\AppInfo\Application;
use OCA\Opds\Calibre\CalibreDb;
use OCA\Opds\Calibre\CalibreLibrary;
use OCA\Opds\Calibre\CalibreReader;
use OCA\Opds\Calibre\Languages;
use OCA\Opds\Calibre\Sqlite;
use OCA\Opds\Db\Book;
use OCA\Opds\Db\BookRepository;
use OCA\Opds\Db\Sorting;
use OCA\Opds\Metadata\FilenameExtractor;
use OCA\Opds\Metadata\MetadataExtractor;
use OCA\Opds\Metadata\Text;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IPreview;
use Psr\Log\LoggerInterface;

/**
 * Walks the configured library folder and keeps the book index in sync.
 */
class LibraryScanner {
    public function __construct(
        private IRootFolder $rootFolder,
        private Config $config,
        private BookRepository $repository,
        private MetadataExtractor $extractor,
        private CoverService $covers,
        private CalibreLibrary $calibre,
        private Columns $columns,
        private Searches $searches,
        private Notes $notes,
        private IPreview $preview,
        private ITimeFactory $time,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Incrementally (re)index the library of a user.
     *
     * @param int|null $timeBudget seconds after which indexing of new/changed files stops (pruning still happens)
     * @param bool $full re-read metadata of every file, even unchanged ones
     */
    public function scan(string $uid, ?int $timeBudget = null, bool $full = false): ScanResult {
        $result = new ScanResult();
        $start = microtime(true);
        $now = $this->time->getTime();
        $readers = [];

        try {
            $userFolder = $this->rootFolder->getUserFolder($uid);
            $rootPath = $this->config->getRoot($uid);
            try {
                $root = $userFolder->get($rootPath);
            } catch (NotFoundException $e) {
                $result->error = 'Library folder "' . $rootPath . '" does not exist';
                return $this->finish($uid, $result, $start, $now);
            }
            if (!$root instanceof Folder) {
                $result->error = '"' . $rootPath . '" is not a folder';
                return $this->finish($uid, $result, $start, $now);
            }

            $files = $this->collectFiles($root, $this->config->getExtensions($uid), $this->config->showsHidden($uid));
            $result->total = count($files);
            $existing = $this->repository->getStates($uid);
            $failed = [];
            if ($this->config->isCalibreEnabled($uid) && Sqlite::available()) {
                $readers = $this->calibre->openAll($uid, $failed);
                $this->columns->update($uid, $readers, $failed !== []);
            }
            $pattern = $this->config->getFilenamePattern($uid);

            $seen = [];
            foreach ($files as $file) {
                $fileId = $file->getId();
                [$reader, $calibreId] = $this->calibreBook($readers, $file);
                if ($reader === null && $this->isExtra($readers, $file)) {
                    $result->total--;
                    continue;
                }
                $seen[$fileId] = true;
                $isNew = !isset($existing[$fileId]);
                $path = $userFolder->getRelativePath($file->getPath()) ?? $file->getPath();
                $rev = $reader !== null ? $reader->revision($calibreId) : '';
                if (!$isNew && $reader === null && $existing[$fileId]['rev'] !== '' && $this->isBelow($file, $failed)) {
                    // Keep what is known until the library can be read again
                    $result->unchanged++;
                    continue;
                }
                if (!$isNew && !$full && $existing[$fileId] === ['etag' => $file->getEtag(), 'path' => $path, 'rev' => $rev]) {
                    $result->unchanged++;
                    continue;
                }
                if ($timeBudget !== null && (microtime(true) - $start) > $timeBudget) {
                    $result->complete = false;
                    continue;
                }
                try {
                    $this->index($uid, $path, $file, $pattern, $now, $reader?->library, $reader?->record($calibreId));
                    $isNew ? $result->added++ : $result->updated++;
                } catch (\Throwable $e) {
                    $result->errors++;
                    $this->logger->warning('OPDS: failed to index ' . $file->getPath() . ': ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
                }
            }

            if ($readers !== [] || $failed !== []) {
                try {
                    $result->searchesChanged = $this->searches->update($uid, $readers, $failed !== []);
                } catch (\Throwable $e) {
                    $this->logger->warning('OPDS: cannot run the virtual libraries and saved searches of ' . $uid . ': ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
                }
                try {
                    $result->notesChanged = $this->notes->update($uid, $readers, $failed !== []);
                } catch (\Throwable $e) {
                    $this->logger->warning('OPDS: cannot read the notes of the Calibre libraries of ' . $uid . ': ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
                }
            }

            $missing = array_keys(array_diff_key($existing, $seen));
            if ($missing !== []) {
                $this->repository->deleteByFileIds($uid, $missing);
                foreach ($missing as $fileId) {
                    $this->covers->delete($uid, (int)$fileId);
                }
                $result->removed = count($missing);
            }
        } catch (\Throwable $e) {
            $result->error = 'Scan failed: ' . $e->getMessage();
            $this->logger->error('OPDS: scan failed for ' . $uid, ['app' => Application::APP_ID, 'exception' => $e]);
        } finally {
            foreach ($readers as $reader) {
                $reader->close();
            }
        }

        return $this->finish($uid, $result, $start, $now);
    }

    /** Brings the index up to date after a book of a Calibre library was edited. */
    public function refreshCalibreBook(string $uid, Folder $library, int $id): void {
        $this->refreshCalibreBooks($uid, $library, [$id]);
    }

    /** @param list<int> $ids */
    public function refreshCalibreBooks(string $uid, Folder $library, array $ids): void {
        [$records, $all, $found] = $this->calibre->read($uid, $library, static fn (CalibreDb $db): array => [
            array_map(static fn (int $id): ?array => $db->get($id), $ids),
            array_keys($db->revisions()),
            self::searchesOf($db),
        ]);
        $userFolder = $this->rootFolder->getUserFolder($uid);
        $extensions = $this->config->getExtensions($uid);
        $now = $this->time->getTime();
        foreach ($records as $record) {
            if ($record === null || $record['path'] === '') {
                continue;
            }
            $folder = $library->get($record['path']);
            if (!$folder instanceof Folder) {
                continue;
            }
            $wanted = [];
            foreach ($record['formats'] as $format => $name) {
                $wanted[CalibreDb::pathKey($name . '.' . $format)] = true;
            }
            foreach ($folder->getDirectoryListing() as $file) {
                // A book added to a library outside the catalog folder stays out of the catalog
                if ($file instanceof File && isset($wanted[CalibreDb::pathKey($file->getName())])
                    && in_array(FilenameExtractor::format($file->getName()), $extensions, true) && $this->calibre->isListed($uid, $file)) {
                    $this->index($uid, $userFolder->getRelativePath($file->getPath()) ?? $file->getPath(), $file, '', $now, $library, $record);
                }
            }
        }
        // A change can take books into or out of virtual libraries and saved searches
        if ($found !== null) {
            $this->searches->sync($uid, $library, $all, $found);
        }
    }

    /** @return array{virtual: array<string,array{query: string, ids: list<int>, error: string}>, saved: array<string,array{query: string, ids: list<int>, error: string}>}|null */
    private static function searchesOf(CalibreDb $db): ?array {
        try {
            return $db->searches();
        } catch (\Throwable $e) {
            // The next scan tries again
            return null;
        }
    }

    /**
     * Takes files out of the index, such as the files of deleted books.
     *
     * @param list<int> $fileIds
     */
    public function forget(string $uid, array $fileIds): void {
        if ($fileIds === []) {
            return;
        }
        $this->repository->deleteByFileIds($uid, $fileIds);
        foreach ($fileIds as $fileId) {
            $this->covers->delete($uid, $fileId);
        }
    }

    /** Run a scan if the configured interval has passed since the last one. */
    public function scanIfStale(string $uid, int $timeBudget = 20): ?ScanResult {
        $interval = $this->config->getScanInterval($uid);
        $last = $this->config->getLastScan($uid);
        $now = $this->time->getTime();
        if ($last === 0 || ($interval > 0 && $now - $last >= $interval * 60)) {
            // Claim the slot first so concurrent requests do not all start scanning
            $this->config->setLastScan($uid, $now);
            return $this->scan($uid, $timeBudget);
        }
        return null;
    }

    public function reset(string $uid): void {
        $this->repository->deleteAll($uid);
        $this->covers->deleteAll($uid);
        $this->notes->deleteAll($uid);
        $this->config->setLastScan($uid, 0);
        $this->config->setLastScanReport($uid, '');
    }

    /**
     * @param string[] $extensions
     * @return File[]
     */
    private function collectFiles(Folder $root, array $extensions, bool $hidden): array {
        $files = [];
        foreach ($extensions as $ext) {
            foreach ($root->search('.' . $ext) as $node) {
                if (!$node instanceof File) {
                    continue;
                }
                // .caltrash holds books deleted in Calibre
                if (FilenameExtractor::format($node->getName()) !== $ext || str_contains($node->getPath(), '/.caltrash/')) {
                    continue;
                }
                if (!$hidden && FilenameExtractor::isHidden($root->getRelativePath($node->getPath()) ?? '')) {
                    continue;
                }
                $files[$node->getId()] = $node;
            }
        }
        uasort($files, static fn (File $a, File $b): int => strcmp($a->getPath(), $b->getPath()));
        return array_values($files);
    }

    /** @param array<string,mixed>|null $record what Calibre knows about the book */
    private function index(string $uid, string $relativePath, File $file, string $pattern, int $now, ?Folder $library = null, ?array $record = null): void {
        $book = $this->repository->findByFileId($uid, $file->getId()) ?? new Book();
        $book->userId = $uid;
        $book->fileId = $file->getId();
        $book->path = $relativePath;
        $book->parent = dirname($relativePath);
        if ($book->parent === '.' || $book->parent === '') {
            $book->parent = '/';
        }
        $book->name = $file->getName();
        $book->etag = $file->getEtag();
        $book->mtime = $file->getMTime();
        $book->size = $file->getSize();
        $book->mimetype = $file->getMimeType();
        $book->format = FilenameExtractor::format($file->getName());
        $book->workKey = '';
        $book->rating = 0;
        $book->languages = [];
        $book->identifiers = [];
        $book->authorSorts = [];
        $book->subjectsNested = false;
        $book->custom = [];
        if ($book->indexedAt === 0) {
            $book->indexedAt = $now;
        }

        if ($library !== null && $record !== null) {
            $this->applyCalibre($uid, $book, $library, $record);
            $this->repository->save($book);
            return;
        }
        $book->metaRev = '';
        $meta = $this->extractor->read($file, $pattern);
        $this->extractor->apply($book, $meta);

        if ($meta->coverData !== null && $this->covers->store($uid, $book->fileId, $meta->coverData)) {
            $book->hasCover = true;
        } else {
            $this->covers->delete($uid, $book->fileId);
            // Nextcloud can render previews of some formats (PDF with Imagick) on request
            $book->hasCover = $this->previewAvailable($file);
        }

        $this->repository->save($book);
    }

    /** @param list<string> $folders */
    private function isBelow(File $file, array $folders): bool {
        foreach ($folders as $folder) {
            if (str_starts_with($file->getPath(), $folder)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<CalibreReader> $readers
     * @return array{0: ?CalibreReader, 1: int}
     */
    private function calibreBook(array $readers, File $file): array {
        foreach ($readers as $reader) {
            $id = $reader->bookId($file);
            if ($id > 0) {
                return [$reader, $id];
            }
        }
        return [null, 0];
    }

    /** @param list<CalibreReader> $readers */
    private function isExtra(array $readers, File $file): bool {
        foreach ($readers as $reader) {
            if ($reader->isExtra($file)) {
                return true;
            }
        }
        return false;
    }

    /**
     * What Calibre knows about a book replaces the metadata inside the file.
     *
     * @param array<string,mixed> $record
     */
    private function applyCalibre(string $uid, Book $book, Folder $library, array $record): void {
        $book->title = $record['title'];
        $book->titleSort = Sorting::titleSortKey($record['sort'] !== '' ? $record['sort'] : $record['title']);
        $book->titleLetter = Sorting::letterOf($book->titleSort);
        $book->authors = $record['authors'] === ['Unknown'] ? [] : $record['authors'];
        $book->authorSort = $book->authors !== [] ? Sorting::fold($record['author_sort']) : '';
        $book->publisher = $record['publisher'];
        $book->series = $record['series'];
        $book->seriesIndex = $record['series_index'];
        $book->subjects = $record['tags'];
        $book->workKey = CalibreReader::workOf($library, $record['id']);
        $languages = array_map(static fn (string $code): string => Languages::fromCalibre($code), $record['languages']);
        $book->language = $languages[0] ?? '';
        $book->languages = count($languages) > 1 ? $languages : [];
        $book->rating = $record['rating'];
        $book->identifiers = $record['identifiers'];
        $book->authorSorts = $record['author_sorts'];
        $book->subjectsNested = $record['tags_hierarchy'];
        $book->custom = array_map(static fn (array $c): array => [
            'key' => Book::columnKey($c['label']),
            'name' => $c['name'],
            'type' => $c['type'],
            'values' => $c['type'] === 'comments' ? [] : $c['values'],
            'text' => $c['type'] === 'comments' ? Text::plain($c['text'], 20000) : $c['text'],
            'sorts' => array_map(static fn (string $v): string => match ($c['type']) {
                'rating' => sprintf('%02d', 10 - (int)$v),
                'bool' => $v === 'Yes' ? '0' : '1',
                'enumeration' => isset($c['order'][$v]) ? sprintf('%04d', $c['order'][$v]) : '',
                default => '',
            }, $c['values']),
            'nested' => $c['hierarchy'],
        ], $record['custom']);
        $book->pubdate = $record['pubdate'];
        $book->pubyear = $book->pubdate !== '' ? (int)substr($book->pubdate, 0, 4) : 0;
        $book->description = Text::plain($record['comments']);
        $book->isbn = $record['identifiers']['isbn'] ?? '';
        $book->metaRev = $record['rev'];
        $added = strtotime($record['timestamp']);
        if ($added !== false && $added > 0) {
            $book->indexedAt = $added;
        }
        $cover = $this->calibre->coverFile($library, $record);
        $book->hasCover = $cover !== null && $this->covers->store($uid, $book->fileId, $cover->getContent());
        if (!$book->hasCover) {
            $this->covers->delete($uid, $book->fileId);
        }
    }

    private function previewAvailable(File $file): bool {
        // Only formats whose first page is a meaningful cover; text previews are not.
        if (!in_array(FilenameExtractor::format($file->getName()), ['pdf', 'djvu', 'djv'], true)) {
            return false;
        }
        try {
            return $this->preview->isAvailable($file);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function finish(string $uid, ScanResult $result, float $start, int $now): ScanResult {
        $result->seconds = round(microtime(true) - $start, 2);
        $result->finishedAt = $now;
        $this->config->setLastScan($uid, $result->error === '' ? $now : 0);
        try {
            $this->config->setLastScanReport($uid, $result->toJson());
        } catch (\JsonException $e) {
            // ignore
        }
        return $result;
    }
}
