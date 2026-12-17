<?php

declare(strict_types=1);

namespace OCA\Opds\Calibre\Search;

/**
 * Turns a search of Calibre into a tree, following calibre/utils/search_query_parser.py:
 * "and" may be left out, "not" binds tightest, then "and", then "or";
 * a word is "location:query" when the location is known, otherwise it is searched everywhere.
 *
 * Nodes: ['or', a, b], ['and', a, b], ['not', a], ['token', location, query]
 */
final class Parser {
    private const OPCODE = 1;
    private const WORD = 2;
    private const QUOTED = 3;

    /** \\ \" \( \) keep their meaning while splitting */
    private const ESCAPES = ['\\\\' => "\x01", '\\"' => "\x02", '\\(' => "\x03", '\\)' => "\x04"];

    /** @var list<array{0: int, 1: string}> */
    private array $tokens = [];
    private int $at = 0;

    /** @param array<string,true> $locations lower-case names that can stand before a colon */
    public function __construct(private array $locations) {
    }

    /** @return array<int,mixed> */
    public function parse(string $query): array {
        $this->tokens = $this->tokenize($query);
        $this->at = 0;
        $tree = $this->orExpression();
        if ($this->at < count($this->tokens)) {
            throw new SearchException('Extra characters at the end of the search');
        }
        return $tree;
    }

    /** @return list<array{0: int, 1: string}> */
    private function tokenize(string $query): array {
        // Text between """ and """ is taken as it is
        $kept = [];
        $query = (string)preg_replace_callback('/"""(.+?)"""/su', static function (array $m) use (&$kept): string {
            $kept[] = $m[1];
            return "\x05" . (count($kept) - 1) . "\x05";
        }, $query);
        $query = strtr($query, self::ESCAPES);
        $restore = static function (string $text) use (&$kept): string {
            $text = (string)preg_replace_callback("/\x05(\\d+)\x05/", static fn (array $m): string => $kept[(int)$m[1]] ?? '', $text);
            return strtr($text, ["\x01" => '\\', "\x02" => '"', "\x03" => '(', "\x04" => ')']);
        };
        $tokens = [];
        $length = strlen($query);
        $at = 0;
        while ($at < $length) {
            if (preg_match('/\G\s+/su', $query, $m, 0, $at) === 1) {
                $at += strlen($m[0]);
                continue;
            }
            $char = $query[$at];
            if ($char === '(' || $char === ')') {
                $tokens[] = [self::OPCODE, $char];
                $at++;
            } elseif (preg_match('/\G@.+?:[^")\s]+/su', $query, $m, 0, $at) === 1 || preg_match('/\G[^"()\s]+/su', $query, $m, 0, $at) === 1) {
                $tokens[] = [self::WORD, $restore($m[0])];
                $at += strlen($m[0]);
            } elseif (preg_match('/\G".*?"/su', $query, $m, 0, $at) === 1) {
                $tokens[] = [self::QUOTED, $restore(substr($m[0], 1, -1))];
                $at += strlen($m[0]);
            } else {
                // A quote that is never closed ends the search, as in Calibre
                break;
            }
        }
        return $tokens;
    }

    private function type(): int {
        return $this->tokens[$this->at][0] ?? 0;
    }

    private function word(): ?string {
        return isset($this->tokens[$this->at]) ? mb_strtolower($this->tokens[$this->at][1]) : null;
    }

    /** @return array<int,mixed> */
    private function orExpression(): array {
        $left = $this->andExpression();
        if ($this->type() !== self::OPCODE && $this->word() === 'or') {
            $this->at++;
            return ['or', $left, $this->orExpression()];
        }
        return $left;
    }

    /** @return array<int,mixed> */
    private function andExpression(): array {
        $left = $this->notExpression();
        if ($this->type() !== self::OPCODE && $this->word() === 'and') {
            $this->at++;
            return ['and', $left, $this->andExpression()];
        }
        $type = $this->type();
        if ((($type === self::WORD || $type === self::QUOTED) && $this->word() !== 'or') || ($type === self::OPCODE && $this->tokens[$this->at][1] === '(')) {
            return ['and', $left, $this->andExpression()];
        }
        return $left;
    }

    /** @return array<int,mixed> */
    private function notExpression(): array {
        if ($this->type() !== self::OPCODE && $this->word() === 'not') {
            $this->at++;
            return ['not', $this->notExpression()];
        }
        return $this->locationExpression();
    }

    /** @return array<int,mixed> */
    private function locationExpression(): array {
        if ($this->type() === self::OPCODE && $this->tokens[$this->at][1] === '(') {
            $this->at++;
            $tree = $this->orExpression();
            if ($this->type() !== self::OPCODE || $this->tokens[$this->at][1] !== ')') {
                throw new SearchException('A ) is missing');
            }
            $this->at++;
            return $tree;
        }
        $type = $this->type();
        if ($type !== self::WORD && $type !== self::QUOTED) {
            throw new SearchException('Invalid search: a word or a field name is missing');
        }
        $text = $this->tokens[$this->at++][1];
        if ($type === self::QUOTED) {
            return ['token', 'all', $text];
        }
        $words = explode(':', $text);
        if (count($words) > 1 && isset($this->locations[mb_strtolower($words[0])])) {
            $location = mb_strtolower(array_shift($words));
            if (count($words) === 1 && $this->type() === self::QUOTED) {
                // location:"quoted words" (the first word is empty)
                return ['token', $location, $this->tokens[$this->at++][1]];
            }
            return ['token', $location, implode(':', $words)];
        }
        return ['token', 'all', $text];
    }
}
