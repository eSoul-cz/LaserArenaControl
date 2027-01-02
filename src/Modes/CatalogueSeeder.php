<?php

declare(strict_types=1);

namespace App\Modes;

use App\Game\Infrastructure\DibiModeCatalogue;
use App\Install\InstallInterface;
use App\Install\InstallPrints;
use Lsr\Core\App;
use Lsr\Db\Connection;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Reads the release's modes into `mode_catalogue` and says which mode each `game_modes` row stands for. Every install
 * and update runs it; an arena's forks stay as they are.
 */
final class CatalogueSeeder implements InstallInterface
{
    use InstallPrints;

    public static function install(bool $fresh = false, ?OutputInterface $output = null): bool {
        try {
            $definitions = App::getServiceByType(CentralDefinitions::class);
            $catalogue = App::getServiceByType(DibiModeCatalogue::class);
            $db = App::getServiceByType(Connection::class);
            assert($definitions !== null && $catalogue !== null && $db !== null);

            $rows = [];
            foreach ($db->query('SELECT [id_mode], [name], [type] FROM [game_modes] ORDER BY [id_mode]')->fetchAll() as $row) {
                /** @var array{id_mode: int, name: string, type: string} $values */
                $values = $row->toArray();
                $rows[] = ['id' => $values['id_mode'], 'name' => $values['name'], 'type' => $values['type']];
            }
            $codes = $definitions->codesOfRows($rows);

            $db->transaction(static function () use ($definitions, $catalogue, $db, $codes): bool {
                foreach ($definitions->modes as $mode) {
                    $catalogue->save($mode);
                }
                // A mode that is not ready stays in the table, out of use like one the release no longer has
                $catalogue->retireCentral($definitions->readyCodes());
                $db->query('DELETE FROM [game_mode_codes]');
                foreach ($codes->codes as $id => $code) {
                    $db->insert('game_mode_codes', ['id_mode' => $id, 'code' => $code['code'], 'preset' => $code['preset']]);
                }
                return true;
            });

            foreach ($codes->ambiguous as $id => $name) {
                self::printWarning('The game mode row ' . $id . ' "' . $name . '" could stand for several modes of the release; it stands for none.', $output);
            }
            foreach ($codes->unknown as $id => $name) {
                self::printInfo('The game mode row ' . $id . ' "' . $name . '" is no mode of the release; it keeps working as it is.', $output);
            }
        } catch (Throwable $e) {
            self::printException($e, $output);
            return false;
        }

        return true;
    }
}
