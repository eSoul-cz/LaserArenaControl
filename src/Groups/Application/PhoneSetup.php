<?php

declare(strict_types=1);

namespace App\Groups\Application;

use App\Core\Info;

/** Whether customers can join by phone: the groups are on and LaserLiga is set up */
final readonly class PhoneSetup
{
    public function __construct(private SessionGroupsSwitch $switch) {
    }

    public function available(): bool {
        return $this->switch->enabled
            && (string) Info::get('liga_api_url', '') !== ''
            && (string) Info::get('liga_api_key', '') !== '';
    }
}
