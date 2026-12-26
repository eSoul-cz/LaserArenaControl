<?php

declare(strict_types=1);

namespace App\Game\Application\Cutover;

use Closure;
use Lsr\Core\Translations;

/**
 * What a cutover run found and did, in plain words, in any language of the application: each line is translated when
 * it is rendered.
 */
final class CutoverReport
{
    private const string SECTION = 'section';
    private const string OK = 'ok';
    private const string INFO = 'info';
    private const string WARN = 'warn';
    private const string FAIL = 'fail';
    private const string ITEM = 'item';
    private const array PREFIXES = [
        self::SECTION => '',
        self::OK      => '  ✓ ',
        self::INFO    => '    ',
        self::WARN    => '  ! ',
        self::FAIL    => '  ✗ ',
        self::ITEM    => '      - ',
    ];

    /** @var list<array{string, Closure(): string}> */
    private array $lines = [];
    private int $failures = 0;

    /** @param Closure(): string $text */
    public function section(Closure $text): void {
        $this->lines[] = [self::SECTION, $text];
    }

    /** @param Closure(): string $text */
    public function ok(Closure $text): void {
        $this->lines[] = [self::OK, $text];
    }

    /** @param Closure(): string $text */
    public function info(Closure $text): void {
        $this->lines[] = [self::INFO, $text];
    }

    /** @param Closure(): string $text */
    public function warn(Closure $text): void {
        $this->lines[] = [self::WARN, $text];
    }

    /** @param Closure(): string $text */
    public function fail(Closure $text): void {
        $this->lines[] = [self::FAIL, $text];
        $this->failures++;
    }

    /** @param Closure(): string $text */
    public function item(Closure $text): void {
        $this->lines[] = [self::ITEM, $text];
    }

    /**
     * The first entries of a list, one item each, and how many more there are.
     *
     * @param list<string> $entries
     */
    public function items(array $entries, int $shown = 20): void {
        foreach (array_slice($entries, 0, $shown) as $entry) {
            $this->item(static fn (): string => $entry);
        }
        $more = count($entries) - $shown;
        if ($more > 0) {
            $this->item(static fn (): string => sprintf(lang('… a další %d', context: 'cutover'), $more));
        }
    }

    public function failed(): bool {
        return $this->failures > 0;
    }

    /**
     * The lines added since `$from` lines, so that a command shows each step as soon as it is done.
     */
    public function render(Translations $translations, string $lang, int $from = 0): string {
        $translations->setLang($lang);
        $text = '';
        foreach (array_slice($this->lines, $from) as [$kind, $line]) {
            $content = $line();
            $text .= $kind === self::SECTION ? "\n" . $content . "\n" : self::PREFIXES[$kind] . $content . "\n";
        }

        return $text;
    }

    public function count(): int {
        return count($this->lines);
    }
}
