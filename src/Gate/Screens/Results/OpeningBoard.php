<?php

declare(strict_types=1);

namespace App\Gate\Screens\Results;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;
use Dom\XPath;

/**
 * A rendered results screen as the blacked-out screen opens: the players and teams of the game before anything is
 * counted, for the script to black out.
 *
 * Who played is in it (names, avatars, titles, team names and colours). Nothing of how they did is: rows and teams stand
 * in a random order, every number is a zero, and what only the winner or the best would have (crowns, ranks, result
 * colours, the QR code of the game, bar heights) is gone.
 */
final class OpeningBoard
{
    /** Classes that tell a result */
    private const string TELLING_CLASSES = '/^(text-(gold|dark-silver|bronze|danger)$|dead$|win|lose)/';
    /** Not `--delay`: the templates count it by the rank. */
    private const array LAYOUT_PROPERTIES = ['--cols', '--rows', '--multiplier'];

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
        // The rank of a player, with whatever stands around its icon.
        foreach (iterator_to_array($root->querySelectorAll('.rank')) as $rank) {
            $rank->replaceChildren();
        }
        // The QR code leads to the results: a black box stands in its place.
        foreach (iterator_to_array($root->querySelectorAll('.info > svg')) as $qr) {
            $box = $document->createElement('span');
            $box->setAttribute('class', 'qr-box');
            $qr->parentNode?->replaceChild($box, $qr);
        }
        // Icons beside a number are the same for everybody; any other one tells something (crown, skull, heart).
        foreach (iterator_to_array($root->querySelectorAll('svg, i')) as $icon) {
            if ($icon->closest('.score, .hits, .deaths, .mines') === null) {
                $icon->remove();
            }
        }
        foreach (iterator_to_array($root->querySelectorAll('img')) as $image) {
            if ($image->closest('.player-avatar, .title') === null) {
                $image->remove();
            }
        }
        self::shuffle($root, '.team');
        self::shuffle($root, '.player');
        foreach (iterator_to_array($root->querySelectorAll('.player .position')) as $index => $position) {
            $position->textContent = ($index + 1) . '.';
        }

        $texts = new XPath($document)->query('.//text()', $root);
        foreach (iterator_to_array($texts) as $text) {
            if ($text instanceof Text && trim($text->data) !== '' && $text->parentElement?->closest('.name, .base, .position, h3, svg') === null) {
                $text->data = preg_match('/\d/', $text->data) === 1 ? '0' : '';
            }
        }
        foreach (iterator_to_array(new XPath($document)->query('.//comment() | .//processing-instruction()', $root)) as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach (iterator_to_array($root->querySelectorAll('*')) as $element) {
            if ($element->closest('svg') === null) {
                self::keepLayout($element);
            }
        }

        // The hidden screen's own template names the game for every mode.
        $classes = preg_replace('/\b(content|results-game-\d+)(?=\s)/', ' ', $classes . ' ') ?? $classes;

        return new self(trim($classes), $root->innerHTML);
    }

    /** Puts the elements of each parent in a random order. */
    private static function shuffle(Element $root, string $selector): void {
        /** @var array<int,array{Element,list<Element>}> $groups */
        $groups = [];
        foreach ($root->querySelectorAll($selector) as $element) {
            $parent = $element->parentElement;
            assert($parent !== null);
            $groups[spl_object_id($parent)] ??= [$parent, []];
            $groups[spl_object_id($parent)][1][] = $element;
        }
        foreach ($groups as [$parent, $elements]) {
            shuffle($elements);
            foreach ($elements as $element) {
                $parent->appendChild($element);
            }
        }
    }

    private static function keepLayout(Element $element): void {
        $style = [];
        foreach (explode(';', (string) $element->getAttribute('style')) as $declaration) {
            if (in_array(trim(explode(':', $declaration, 2)[0]), self::LAYOUT_PROPERTIES, true)) {
                $style[] = trim($declaration);
            }
        }
        $classes = preg_split('/\s+/', (string) $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $classes = array_filter($classes, static fn (string $class): bool => preg_match(self::TELLING_CLASSES, $class) !== 1);
        foreach (iterator_to_array($element->attributes) as $attribute) {
            if (str_starts_with($attribute->name, 'data-') || in_array($attribute->name, ['id', 'style', 'class'], true)) {
                $element->removeAttribute($attribute->name);
            }
        }
        if ($classes !== []) {
            $element->setAttribute('class', implode(' ', $classes));
        }
        if ($style !== []) {
            $element->setAttribute('style', implode('; ', $style));
        }
    }
}
