<?php

declare(strict_types=1);

namespace App\Http\Templates\Settings;

use App\Agent\AgentStatus;
use App\GameModels\Vest;
use App\Http\Templates\AutoFillParameters;
use App\Models\System;
use Lsr\Core\Controllers\TemplateParameters;

class SystemsSettingsParameters extends TemplateParameters
{
    use AutoFillParameters;

    /** @var System[] */
    public array $systems = [];

    /** @var Vest[][] */
    public array $vests = [];
    /** @var Vest[][][] Vest at [System][Row][Column] */
    public array $vestsGrid = [];
    /** @var int[] */
    public array $columnCounts = [];
    /** @var int[] */
    public array $rowCounts = [];
    /** @var array<int, AgentStatus> The agent connection state by system id */
    public array $agentStatuses = [];
    /** @var array<int, bool> Whether the version chosen for the system, not installed yet, cannot be handed out */
    public array $damagedChoices = [];
    /** Id of the system whose tab is open */
    public ?int $activeSystem = null;
    /** Whether the download for a console PC carries the program itself */
    public bool $programAvailable = false;
    /** @var list<string> Versions of the console PC's program LAC holds, newest first */
    public array $programVersions = [];
}
