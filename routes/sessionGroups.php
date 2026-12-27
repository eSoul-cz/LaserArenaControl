<?php

declare(strict_types=1);

/**
 * @file  sessionGroups.php
 * @brief The session groups of the new game page. Only with the switch: without it none of these routes exists.
 */

use App\Core\App;
use App\Groups\Application\SessionGroupsSwitch;
use App\Groups\Http\GroupsController;
use App\Groups\Http\PeopleController;
use App\Groups\Http\TeamsController;
use Lsr\Core\Routing\Router;

/** @var Router $this */

$switch = App::getServiceByType(SessionGroupsSwitch::class);
if ($switch?->enabled !== true) {
    return;
}

$groups = $this->group('/groups');
$groups->get('', [GroupsController::class, 'list']);
$groups->post('', [GroupsController::class, 'create']);

$group = $groups->group('{groupId}');
$group->get('', [GroupsController::class, 'detail']);
$group->patch('', [GroupsController::class, 'update']);
$group->post('archive', [GroupsController::class, 'archive']);
$group->post('restore', [GroupsController::class, 'restore']);

$people = $group->group('people');
$people->post('', [PeopleController::class, 'add']);
$person = $people->group('{personId}');
$person->patch('', [PeopleController::class, 'update']);
$person->delete('', [PeopleController::class, 'delete']);
$person->post('merge', [PeopleController::class, 'merge']);
$person->post('distinct', [PeopleController::class, 'distinct']);

$teams = $group->group('teams');
$teams->post('', [TeamsController::class, 'add']);
$teams->post('divide', [TeamsController::class, 'divide']);
$team = $teams->group('{teamId}');
$team->patch('', [TeamsController::class, 'update']);
$team->delete('', [TeamsController::class, 'delete']);
