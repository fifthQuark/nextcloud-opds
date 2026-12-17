<?php

declare(strict_types=1);

namespace OCA\Opds\Calibre\Search;

/** A search that cannot be run: invalid, or using what only Calibre itself can evaluate. */
class SearchException extends \RuntimeException {
}
