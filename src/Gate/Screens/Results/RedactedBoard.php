<?php

declare(strict_types=1);

namespace App\Gate\Screens\Results;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;

/**
 * A rendered results screen with everything it says blacked out, its layout and its number of players and teams kept.
 *
 * Nothing of the game stays in it: the content of every innermost block becomes one bar of the same kind (also where a
 * block was empty, as the winner's crown is for the others), words between blocks become a bar too, other things there are
 * dropped (avatars, icons, the QR code), and of the attributes only the layout's classes and custom properties are kept.
 */
final class RedactedBoard
{
    private const array BLOCKS = ['div', 'section', 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'h1', 'h2', 'h3', 'h4', 'p'];
    /** Classes that tell a result or a team's colour */
    private const string TELLING_CLASSES = '/^(text-(?!center$|end$)|bg-|dead$|win|lose)/';
    private const array LAYOUT_PROPERTIES = ['--cols', '--rows', '--multiplier', '--delay'];

    private function __construct(public readonly string $classes, public readonly string $html) {
    }

    /** @param string $page A results screen, as a whole page or as the gate reloads it */
    public static function of(string $page): self {
        $document = HTMLDocument::createFromString($page, LIBXML_NOERROR, 'UTF-8');
        $content = $document->querySelector('main > div.content');
        $root = $content ?? $document->body;
        $classes = $content !== null
            ? (string) $content->getAttribute('class')
            : (string) $document->querySelector('meta[name="container-classes"]')?->getAttribute('content');
        assert($root !== null);
        foreach (iterator_to_array($root->querySelectorAll('meta, script, link, style')) as $element) {
            $element->remove();
        }
        self::keepBlocks($root);
        return new self(trim(str_replace('content ', ' ', $classes . ' ')), $root->innerHTML);
    }

    private static function keepBlocks(Element $element): void {
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof Element && in_array($child->localName, self::BLOCKS, true)) {
                self::redact($child);
            } elseif ($child instanceof Text && trim($child->data) !== '') {
                // Words between blocks, as a team's name under its crown
                $element->replaceChild(self::bar($element), $child);
            } else {
                $element->removeChild($child);
            }
        }
    }

    private static function redact(Element $element): void {
        self::keepLayout($element);
        foreach ($element->children as $child) {
            if (in_array($child->localName, self::BLOCKS, true)) {
                self::keepBlocks($element);
                return;
            }
        }
        $element->replaceChildren(self::bar($element));
    }

    private static function bar(Element $parent): Element {
        $bar = $parent->ownerDocument?->createElement('span');
        assert($bar !== null);
        $bar->setAttribute('class', 'redacted');
        return $bar;
    }

    private static function keepLayout(Element $element): void {
        $classes = preg_split('/\s+/', (string) $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $classes = array_filter($classes, static fn (string $class): bool => preg_match(self::TELLING_CLASSES, $class) !== 1);
        $style = [];
        foreach (explode(';', (string) $element->getAttribute('style')) as $declaration) {
            if (in_array(trim(explode(':', $declaration, 2)[0]), self::LAYOUT_PROPERTIES, true)) {
                $style[] = trim($declaration);
            }
        }
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $element->removeAttribute($attribute->name);
        }
        if ($classes !== []) {
            $element->setAttribute('class', implode(' ', $classes));
        }
        if ($style !== []) {
            $element->setAttribute('style', implode('; ', $style));
        }
    }
}
