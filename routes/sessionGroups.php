<?php

declare(strict_types=1);

/**
 * @file  sessionGroups.php
 * @brief The session groups of the new game page. Only with the switch: without it none of these routes exists.
 */

use App\Core\App;
use App\Groups\Application\SessionGroupsSwitch;
use App\Groups\Http\GroupsController;
use App\Groups\Http\JoinController;
use App\Groups\Http\PaymentsController;
use App\Groups\Http\PeopleController;
use App\Groups\Http\PrintController;
use App\Groups\Http\QueueController;
use App\Groups\Http\ResultsController;
use App\Groups\Http\TabletDeviceController;
use App\Groups\Http\TabletGroupController;
use App\Groups\Http\TabletPageController;
use App\Groups\Http\TabletsController;
use App\Groups\Http\TeamsController;
use Lsr\Core\Routing\Router;
use Lsr\Inertia\Middleware\InertiaMiddleware;

/** @var Router $this */

$switch = App::getServiceByType(SessionGroupsSwitch::class);
if ($switch?->enabled !== true) {
    return;
}

$groups = $this->group('/groups');
$groups->get('', [GroupsController::class, 'list']);
$groups->post('', [GroupsController::class, 'create']);
$groups->get('running', [GroupsController::class, 'running']);
$groups->get('hidden', [GroupsController::class, 'hidden']);

$group = $groups->group('{groupId}');
$group->get('', [GroupsController::class, 'detail']);
$group->patch('', [GroupsController::class, 'update']);
$group->post('archive', [GroupsController::class, 'archive']);
$group->post('restore', [GroupsController::class, 'restore']);
$group->post('merge/undo', [PeopleController::class, 'unmerge']);
$group->post('announce', [GroupsController::class, 'announce']);
$group->get('print', [PrintController::class, 'ranking']);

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
$teams->post('divide/undo', [TeamsController::class, 'undoDivide']);
$team = $teams->group('{teamId}');
$team->patch('', [TeamsController::class, 'update']);
$team->delete('', [TeamsController::class, 'delete']);

$queue = $group->group('queue');
$queue->post('', [QueueController::class, 'add']);
$queue->patch('', [QueueController::class, 'reorder']);
$queue->post('generate', [QueueController::class, 'generate']);
$item = $queue->group('{itemId}');
$item->patch('', [QueueController::class, 'update']);
$item->delete('', [QueueController::class, 'delete']);

$payments = $group->group('payments');
$payments->post('', [PaymentsController::class, 'pay']);
$payments->post('undo', [PaymentsController::class, 'undo']);

$group->group('games')->group('{code}')->post('persons', [ResultsController::class, 'assign']);
$group->post('tablet', [TabletsController::class, 'send']);
$group->post('join', [JoinController::class, 'open']);

$tablets = $this->group('/tablets');
$tablets->get('', [TabletsController::class, 'list']);
$tablet = $tablets->group('{tabletId}');
$tablet->delete('', [TabletsController::class, 'forget']);
$tablet->delete('group', [TabletsController::class, 'takeBack']);

// The customers' tablet: only what its key and the token of a sent group let it do
$public = $this->group('public')->group('tablet');
$public->get('', [TabletPageController::class, 'show'])->middleware($this->serviceRef(InertiaMiddleware::class))->name('public-tablet');
$public->post('devices', [TabletDeviceController::class, 'register']);
$public->get('device', [TabletDeviceController::class, 'device']);

$sent = $public->group('group');
$sent->get('', [TabletGroupController::class, 'show']);
$sent->patch('', [TabletGroupController::class, 'rename']);
$sent->post('join', [TabletGroupController::class, 'join']);
$sent->get('games/{code}', [TabletGroupController::class, 'game']);
$sent->get('players', [TabletGroupController::class, 'players']);
$sent->post('people', [TabletGroupController::class, 'addPeople']);
$sent->group('people')->group('{personId}')
    ->patch('', [TabletGroupController::class, 'updatePerson'])
    ->delete('', [TabletGroupController::class, 'deletePerson']);
$sent->post('teams', [TabletGroupController::class, 'addTeam']);
$sent->group('teams')->post('divide', [TabletGroupController::class, 'divide']);
$sent->group('teams')->group('{teamId}')
    ->patch('', [TabletGroupController::class, 'updateTeam'])
    ->delete('', [TabletGroupController::class, 'deleteTeam']);
$sent->post('queue', [TabletGroupController::class, 'queue']);
$sent->group('queue')->post('generate', [TabletGroupController::class, 'generate']);
$sent->group('queue')->group('{itemId}')->delete('', [TabletGroupController::class, 'unqueue']);
