<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Groups\Application\GroupChanges;
use App\Groups\Application\GroupError;
use App\Groups\Application\Paying;
use App\Groups\Application\SessionGroupsSwitch;
use App\Groups\Infrastructure\GroupMirror;
use App\Models\GameGroup;
use App\Models\Group\PlayerPayInfoDto;
use App\Models\PriceGroup;
use Dibi\Row;
use JsonException;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Request;
use Lsr\Db\DB;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Lsr\Orm\ModelRepository;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class GameGroups extends Controller
{
    public function __construct(
        private readonly SessionGroupsSwitch $sessionGroups,
        private readonly GroupMirror         $mirror,
        private readonly GroupChanges        $groupChanges,
        private readonly Paying              $paying,
    ) {
    }

    /**
     * @param  Request  $request
     * @return ResponseInterface
     * @throws JsonException
     * @throws ValidationException
     * @throws Throwable
     */
    public function listGroups(Request $request): ResponseInterface {
        $groups = $request->getGet('all') !== null ? GameGroup::getAllByDate() : GameGroup::getActiveByDate();
        $data = [];
        if ($request->getGet('basic') !== null) {
            foreach ($groups as $group) {
                $data[] = $group->jsonSerialize();
            }
        } else {
            GameGroup::preloadPlayers($groups);
            foreach ($groups as $group) {
                $groupData = $group->jsonSerialize();
                $groupData['players'] = $group->players;
                $groupData['teams'] = $group->teams;
                $data[] = $groupData;
            }
        }
        return $this->respond($data);
    }

    public function findGroups(Request $request): ResponseInterface {
        /** @var string $search */
        $search = $request->getGet('search', '');

        return $this->respond(
            array_values(
                GameGroup::query()
                    ->where('[name] LIKE %~like~', $search)
                    ->where('[active] = 1')
                    ->get(),
            ),
        );
    }

    /**
     * @param  GameGroup  $group
     * @return ResponseInterface
     * @throws JsonException
     * @throws Throwable
     */
    public function getGroup(GameGroup $group): ResponseInterface {
        $groupData = $group->jsonSerialize();
        $groupData['players'] = $group->players;
        return $this->respond($groupData);
    }

    /**
     * @param  Request  $request
     *
     * @return ResponseInterface
     * @throws JsonException
     */
    public function create(Request $request): ResponseInterface {
        $group = new GameGroup();
        /** @var string $name */
        $name = $request->getPost('name', lang('Skupina %s', format: [date('d.m.Y H:i')]));
        $group->name = $name;
        try {
            if ( ! $group->save()) {
                return $this->respond(['error' => 'Save failed'], 500);
            }
        } catch (ValidationException $e) {
            return $this->respond(['error' => 'Validation failed', 'exception' => $e->getMessage()], 400);
        }
        GameGroup::clearModelCache();
        return $this->respond(['status' => 'ok', 'id' => $group->id]);
    }

    /**
     * Change a group: its name, whether it is active, its `meta` (the payments).
     *
     * `meta` replaces the stored one. With `expectedPayment`, the payments as the client read them, nothing is written
     * when somebody saved them since: the answer is 409 with the group's `meta` as it is now.
     *
     * @param  GameGroup  $group
     * @param  Request  $request
     *
     * @return ResponseInterface
     * @throws JsonException
     * @throws Throwable
     */
    public function update(GameGroup $group, Request $request): ResponseInterface {
        // A group brought back in the settings is one of the new drawer from then on: the clearing up would take one of
        // the old drawer, unused for long, out again within the hour
        if ($this->sessionGroups->enabled && ! $group->active && self::activates($request)) {
            try {
                $this->groupChanges->open((int) $group->id);
            } catch (GroupError $e) {
                return $this->respond(['error' => $e->getMessage()], $e->status);
            }
        }
        $revision = null;
        $connection = DB::getConnection();
        $connection->begin();
        try {
            // Locked until the commit: two saves of one group are written one after the other, each over what the
            // other stored, not over what its request read before.
            $row = DB::query('SELECT * FROM %n WHERE [id_group] = %i FOR UPDATE', GameGroup::TABLE, $group->id)->fetch();
            ModelRepository::clearInstances(GameGroup::class);
            $stored = $row instanceof Row ? GameGroup::get((int) $group->id, $row) : null;
            $paidBefore = $stored?->getMeta()['payment'] ?? [];
            $response = $stored === null
                ? $this->respond(['error' => 'Group not found'], 404)
                : $this->change($stored, $request);
            // A session group keeps the same name, state and payments as this one
            if ($this->sessionGroups->enabled && $stored !== null && $response->getStatusCode() === 200) {
                $revision = $this->mirror->follow((int) $group->id);
                /** @var null|array{payment?:mixed}|string $meta */
                $meta = $request->getPost('meta');
                if ($revision !== null && is_array($meta) && is_array($meta['payment'] ?? null)) {
                    $this->paying->legacy((int) $group->id, $paidBefore, $stored->getMeta()['payment'] ?? []);
                }
            }
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollback();
            throw $e;
        }
        // Once more, now that the change can be seen: a read made before the commit may have cached the old row.
        $group->clearCache();
        if ($revision !== null) {
            $this->groupChanges->publish((int) $group->id, $revision);
        }
        return $response;
    }

    private static function activates(Request $request): bool {
        /** @var bool|string|numeric|null $active */
        $active = $request->getPost('active');

        return (is_bool($active) && $active) || (is_numeric($active) && ((int)$active) === 1) || $active === 'true';
    }

    /**
     * @throws JsonException
     * @throws Throwable
     */
    private function change(GameGroup $group, Request $request): ResponseInterface {
        /** @var string $name */
        $name = $request->getPost('name', '');
        if ( ! empty($name)) {
            $group->name = $name;
        }
        if ($request->getPost('active') !== null) {
            $group->active = self::activates($request);
        }

        // The payments as the client read them: they are written over only if nobody saved them since.
        $expected = $request->getPost('expectedPayment');
        if (is_array($expected)) {
            $stored = array_map(
                static fn (PlayerPayInfoDto $payment): array => $payment->jsonSerialize(),
                $group->getMeta()['payment'] ?? [],
            );
            // Loose comparison: the order of the players and of their fields does not matter.
            if ($stored != $expected) {
                return $this->respond(['error' => 'Payments changed meanwhile', 'meta' => $group->getMeta()], 409);
            }
        }

        /** @var null|array{payment?:array<string,array<string,mixed>>|mixed}|string $meta */
        $meta = $request->getPost('meta');
        if ($meta !== null && is_array($meta)) {
            if (isset($meta['payment']) && is_array($meta['payment'])) {
                foreach ($meta['payment'] as $key => $data) {
                    $meta['payment'][$key] = new PlayerPayInfoDto(...$data);
                }
            }
            $group->setMeta($meta);
        }

        try {
            if ( ! $group->save()) {
                return $this->respond(['error' => 'Save failed'], 500);
            }
        } catch (ValidationException $e) {
            return $this->respond(['error' => 'Validation failed', 'exception' => $e->getMessage()], 400);
        }
        return $this->respond(['status' => 'ok', 'id' => $group->id]);
    }

    /**
     * @param  GameGroup  $group
     * @return ResponseInterface
     * @throws JsonException
     * @throws ValidationException
     * @throws TemplateDoesNotExistException
     */
    public function printPlayerList(GameGroup $group): ResponseInterface {
        $this->params['group'] = $group;
        $this->params['priceGroups'] = PriceGroup::getAll();
        // A player keeps a category deleted since: its name is still printed.
        $this->params['allPriceGroups'] = PriceGroup::query()->get();
        return $this->view('components/groups/groupPrint');
    }
}
