<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Models\System;
use App\Tools\GameLoading\GameLoadDirectory;
use JsonException;

/**
 * `0000.settings.json` beside the load file: the `settings` the console is to get with the load of the game `0000.game`
 * holds. Every load writes it or deletes it, and it is sent only with a load of the style it names, so a setting of an
 * earlier game never reaches the console.
 */
final class StyleSettingsFile
{
    public const string NAME = '0000.settings.json';

    /**
     * @param array<string, string> $settings
     * @param array<string, mixed>  $setup    `meta.setup` of the game, for what to offer when the write fails
     */
    public static function write(string $directory, string $style, array $settings, array $setup): void {
        $file = trailingSlashIt($directory) . self::NAME;
        file_put_contents(
            $file,
            json_encode(['style' => $style, 'settings' => $settings, 'setup' => $setup], JSON_THROW_ON_ERROR),
        );
    }

    public static function delete(string $directory): void {
        $file = trailingSlashIt($directory) . self::NAME;
        if (is_file($file)) {
            unlink($file);
        }
    }

    /**
     * The settings for a load of `$style` on the system; null when the last load wrote none for it.
     *
     * @return array{style: string, settings: array<string, string>, setup: array<string, mixed>}|null
     */
    public static function read(System $system, string $style): ?array {
        $file = trailingSlashIt(GameLoadDirectory::for($system)) . self::NAME;
        if ( ! is_file($file)) {
            return null;
        }
        try {
            $data = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if ( ! is_array($data) || ($data['style'] ?? null) !== $style || ! is_array($data['settings'] ?? null) || $data['settings'] === []) {
            return null;
        }

        /** @var array{style: string, settings: array<string, string>, setup?: array<string, mixed>} $data */
        return ['style' => $data['style'], 'settings' => $data['settings'], 'setup' => $data['setup'] ?? []];
    }
}
