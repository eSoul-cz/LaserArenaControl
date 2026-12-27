<?php

declare(strict_types=1);

/**
 * @file  config/di/environment.php
 * @brief Environment variables that override the DI parameters defined in the neon files (only the ones that are set)
 *
 * The variables and the parameters they replace are listed in {@see EnvironmentParameters::MAP}. The variables of
 * OpenTelemetry also schedule the job that reports the state of the arena.
 */

use App\Core\Di\EnvironmentParameters;
use App\Core\Telemetry\Telemetry;
use App\Game\Application\Cutover\CutoverPreflight;

$env = EnvironmentParameters::reader(ROOT);
$parameters = EnvironmentParameters::collect($env);
// With the switch to the unified game tables on, the import takes the mode mapping the cutover keeps for the arena. The
// container may be compiled before the cutover wrote the file, so only its path is decided here.
if (
    ($parameters['unifiedGames']['enabled'] ?? false) === true
    && ! isset($parameters['modeSnapshot']['mappingFile'])
) {
    $parameters['modeSnapshot']['mappingFile'] = CutoverPreflight::MAPPING;
}
$config = ['parameters' => $parameters];
// Session groups leave the drawer 12 hours after their last game, so they are looked at every hour, not once a day
// Only with the unified tables, as the session groups themselves: otherwise the old clean-up runs, once a day
if (
    ($parameters['sessionGroups']['enabled'] ?? false) === true
    && ($parameters['unifiedGames']['enabled'] ?? false) === true
) {
    $config['scheduler']['jobs']['clearGroups']['cron'] = '30 * * * *';
}
if (Telemetry::isEnabled($env)) {
    // A branch, not a value: the variables of OpenTelemetry switch the export (config/di/extensions/otel.neon)
    $config['parameters']['telemetry']['enabled'] = true;
    // State worth an alert (agents, imports, outbox, certificate): scheduled only while there is an export
    $config['scheduler']['jobs']['arenaMetrics'] = [
        'every' => '1 minute',
        'task'  => '@cron.arenaMetrics',
        'group' => 'maintenance',
    ];
}

return $config;
