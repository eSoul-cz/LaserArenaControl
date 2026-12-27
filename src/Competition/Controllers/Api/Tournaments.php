<?php

declare(strict_types=1);

namespace App\Competition\Controllers\Api;

use App\Competition\Models\Tournament;
use App\Competition\Services\TournamentApiData;
use App\Competition\Services\TournamentProvider;
use Lsr\Core\Controllers\ApiController;
use Psr\Http\Message\ResponseInterface;

class Tournaments extends ApiController
{
    public function __construct(
        private readonly TournamentProvider $tournamentProvider,
        private readonly TournamentApiData  $data,
    ) {
    }

    public function getAll(): ResponseInterface {
        return $this->respond(array_map($this->data->values(...), array_values(Tournament::getAll())));
    }

    public function get(Tournament $tournament): ResponseInterface {
        return $this->respond($this->data->values($tournament) + $this->data->details($tournament));
    }

    public function sync(): ResponseInterface {
        if ($this->tournamentProvider->sync()) {
            return $this->respond(['status' => 'ok']);
        }
        return $this->respond(['status' => 'error'], 500);
    }

    public function recalculatePoints(Tournament $tournament): ResponseInterface {
        $this->tournamentProvider->recalcTeamPoints($tournament);

        $this->tournamentProvider->syncGames($tournament);

        return $this->respond(['status' => 'ok']);
    }

    public function syncGames(Tournament $tournament): ResponseInterface {
        if ($this->tournamentProvider->syncGames($tournament)) {
            return $this->respond(['status' => 'ok']);
        }
        return $this->respond(['status' => 'error'], 500);
    }
}
