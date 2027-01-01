<?php

declare(strict_types=1);

namespace App\Groups\Http;

use App\Core\Info;
use App\Groups\Application\GroupChanges;
use App\Groups\Application\GroupDetails;
use App\Groups\Application\GroupError;
use App\Groups\Infrastructure\GroupRepository;
use App\Groups\Infrastructure\GroupSyncRepository;
use DateTimeImmutable;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\SvgWriter;
use Psr\Http\Message\ResponseInterface;

/** The printed sheet of a group: its ranking and the way to its results on LaserLiga */
class PrintController extends GroupController
{
    public function __construct(
        private readonly GroupDetails        $details,
        private readonly GroupChanges        $changes,
        private readonly GroupRepository     $repository,
        private readonly GroupSyncRepository $sent,
    ) {
    }

    public function ranking(int $groupId): ResponseInterface {
        try {
            $this->changes->open($groupId);
            $group = $this->details->detail($groupId);
        } catch (GroupError $e) {
            return $this->respond($e->getMessage(), $e->status);
        }

        $games = $this->repository->groupGames([$groupId])[$groupId] ?? [];
        usort($games, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        // The group's page, once LaserLiga said where it is. Until then its latest game, whose page is one tap from it.
        $url = $this->sent->url($groupId);
        $latest = array_last($games);
        if ($url === null && $latest !== null) {
            /** @var string $liga */
            $liga = Info::get('liga_api_url');
            $url = trailingSlashIt($liga) . 'g/' . $latest['code'];
        }
        $qr = null;
        if ($url !== null) {
            $qr = new Builder(
                writer: new SvgWriter(),
                data: $url . (str_contains($url, '?') ? '&' : '?') . 'mtm_campaign=QR&mtm_kwd=group',
                encoding: new Encoding('UTF-8'),
                errorCorrectionLevel: ErrorCorrectionLevel::Low,
                margin: 0,
            )->build()->getString();
        }
        $this->title = 'Pořadí skupiny';
        $this->params['group'] = $group;
        $this->params['date'] = $games === [] ? new DateTimeImmutable() : $games[0]['start'];
        $this->params['url'] = $url;
        $this->params['qr'] = $qr;

        return $this->view('components/groups/groupRankingPrint');
    }
}
