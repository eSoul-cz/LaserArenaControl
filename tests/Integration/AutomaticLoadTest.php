<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Agent\Commands\AgentCommand;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\RedisAgentCommandQueue;
use App\Core\App;
use App\Game\Infrastructure\DibiLoadSnapshots;
use App\GameModels\Factory\GameModeFactory;
use App\Models\SystemType;
use App\Tools\Console\ConsoleBusyException;
use App\Tools\GameLoading\Evo5GameLoader;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Redis;
use Tests\Support\Agent\AutomaticLoadWorld;

/**
 * Loading a game with its mode on a console LAC set up (docs/automatic-modes.md, "The load"): what the console is sent,
 * every reply and fault of the program, writes ahead of a load, and what stays as before on other consoles. Through the
 * real application and Redis; needs the installed database, run with `composer test:db`.
 */
final class AutomaticLoadTest extends TestCase
{
    private ?AutomaticLoadWorld $world = null;

    protected function tearDown(): void {
        $this->world?->close();
        $this->world = null;
    }

    #[Test]
    public function the_console_gets_the_working_style_with_the_whole_definition_of_the_game(): void {
        $world = $this->world();

        [$status, $answer] = $world->load(['preset' => '13min', 'adjust' => ['playTime' => '12', 'mines' => 'true']]);

        self::assertSame(200, $status, json_encode($answer) ?: '');
        self::assertSame('LAC-TDM', $answer['values']['mode']);
        self::assertSame(['automatic' => true, 'why' => null, 'notRanked' => false, 'reasons' => []], $answer['values']['setup']);
        $setup = $world->meta()['setup'];
        self::assertSame(
            ['v' => 1, 'modeId' => 1, 'code' => 'tdm', 'preset' => '13min', 'presetName' => $setup['presetName'], 'adjust' => ['playTime' => 12, 'mines' => true], 'notRanked' => false, 'reasons' => []],
            $setup,
        );
        self::assertNotSame('', $setup['presetName']);
        $file = $world->settingsFile();
        self::assertSame('LAC-TDM', $file['style'] ?? null);
        self::assertSame('12', $file['settings']['PlayTime']);
        self::assertGreaterThan(150, count($file['settings']), 'the whole definition, not the changes');
        self::assertArrayNotHasKey('Title', $file['settings']);

        [$status, $answer] = $world->control('loadSafe', 'LAC-TDM');

        self::assertSame(202, $status);
        self::assertSame('writing', $answer['values']['console']['state']);
        $command = $world->command();
        self::assertSame(['load', 'LAC-TDM'], [$command['type'], $command['mode']]);
        self::assertSame($file['settings'], $command['settings']);
        self::assertArrayHasKey('game', $command);
        self::assertSame('writing', $world->run()['state'], 'kept for a page that was reloaded');

        $world->reply($command);

        $run = $world->run();
        self::assertSame(['load', 'done', 'written', null], [$run['kind'], $run['state'], $run['settings'], $run['fallback']]);
        $meta = $world->meta();
        $snapshot = App::getServiceByType(DibiLoadSnapshots::class)->find($meta['hash'] . '-' . $meta['loadTime']);
        self::assertSame(['tdm', '13min', 12], [$snapshot?->modeCode, $snapshot?->presetCode, $snapshot?->values['playTime']]);
    }

    #[Test]
    public function a_variation_that_does_not_keep_the_rank_marks_the_game(): void {
        $world = $this->world();

        [, $answer] = $world->load(['adjust' => ['lives' => 5]]);

        self::assertSame(['lives'], $answer['values']['setup']['reasons']);
        self::assertTrue($world->meta()['setup']['notRanked']);
        self::assertSame('5', $world->settingsFile()['settings']['Lives'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}> Reply, what became of the style
     */
    public static function failedReplies(): iterable {
        yield 'the console plays' => [['ok' => false, 'code' => 'busy', 'settings' => 'notWritten'], 'notWritten'];
        yield 'an editor is open' => [['ok' => false, 'code' => 'console', 'message' => 'a dialog is open', 'settings' => 'notWritten'], 'notWritten'];
        yield 'the writer is off' => [['ok' => false, 'code' => 'unsupported', 'settings' => 'notWritten'], 'notWritten'];
        yield 'the console did not read it' => [['ok' => false, 'code' => 'timeout', 'settings' => 'unconfirmed'], 'unconfirmed'];
        yield 'written, not loaded' => [['ok' => false, 'code' => 'console', 'settings' => 'written'], 'written'];
        yield 'a reply without the field' => [['ok' => false, 'code' => 'internal'], 'unconfirmed'];
        yield 'loaded, the field missing' => [['ok' => true], 'unconfirmed'];
    }

    /**
     * @param array<string, mixed> $reply
     */
    #[Test]
    #[DataProvider('failedReplies')]
    public function a_write_that_did_not_end_well_offers_the_plain_style_and_loads_nothing_itself(array $reply, string $settings): void {
        $world = $this->world();
        $world->load(['preset' => '13min', 'adjust' => ['lives' => 5]]);
        $world->control('loadSafe', 'LAC-TDM');

        $world->reply($world->command(), $reply);

        $run = $world->run();
        self::assertSame(['failed', $settings], [$run['state'], $run['settings']]);
        self::assertNotSame('', $run['message']);
        self::assertSame($settings, $run['fallback']['settings']);
        self::assertSame(['TDM 13', '13min'], [$run['fallback']['title'], $run['fallback']['preset']]);
        self::assertSame(['lives'], array_column($run['fallback']['differences'], 'key'));
        self::assertSame('5', $run['fallback']['differences'][0]['wanted']);
        self::assertSame([], $world->commands(), 'nothing is loaded by itself');
    }

    #[Test]
    public function accepting_the_offer_loads_the_plain_style_without_the_variations(): void {
        $world = $this->world();
        $world->load(['preset' => '13min', 'adjust' => ['lives' => 5]]);
        $world->control('loadSafe', 'LAC-TDM');
        $world->reply($world->command(), ['ok' => false, 'code' => 'console', 'settings' => 'notWritten']);

        [, $answer] = $world->load(['preset' => '13min', 'adjust' => ['lives' => 5], 'plain' => true]);

        self::assertSame('TDM 13', $answer['values']['mode']);
        self::assertFalse($answer['values']['setup']['automatic']);
        self::assertFalse($answer['values']['setup']['notRanked']);
        self::assertNull($world->settingsFile());
        self::assertSame([], $world->meta()['setup']['adjust']);

        [$status] = $world->answering(static fn (): array => $world->control('loadSafe', 'TDM 13'));

        self::assertSame(200, $status);
        self::assertNull($world->run(), 'the failed write is over');
    }

    #[Test]
    public function a_retry_of_a_written_game_sends_the_same_settings_again(): void {
        $world = $this->world();
        $world->load(['adjust' => ['playTime' => 7]]);
        $world->control('loadSafe', 'LAC-TDM');
        $first = $world->command();
        $world->reply($first, ['ok' => false, 'code' => 'console', 'settings' => 'written']);

        $world->control('loadSafe', 'LAC-TDM');

        $second = $world->command();
        self::assertSame($first['settings'], $second['settings']);
        $world->reply($second);
        self::assertSame('done', $world->run()['state']);
    }

    #[Test]
    public function two_games_in_a_row_each_send_their_own_whole_definition(): void {
        $world = $this->world();
        $world->load(['adjust' => ['playTime' => 7, 'lives' => 5]]);
        $world->control('loadSafe', 'LAC-TDM');
        $first = $world->command();
        $world->reply($first);

        $world->load(['preset' => '13min-mines']);
        $world->control('loadSafe', 'LAC-TDM');
        $second = $world->command();
        $world->reply($second);

        self::assertSame(array_keys($first['settings']), array_keys($second['settings']), 'nothing is left over');
        self::assertSame(['7', '5'], [$first['settings']['PlayTime'], $first['settings']['Lives']]);
        self::assertSame(['13', '999'], [$second['settings']['PlayTime'], $second['settings']['Lives']]);
        self::assertSame('done', $world->run()['state']);
    }

    #[Test]
    public function a_start_on_a_console_standing_by_loads_with_the_settings(): void {
        $world = $this->world();
        $world->load();

        [$status] = $world->control('startSafe', 'LAC-TDM');

        self::assertSame(202, $status);
        $command = $world->command();
        self::assertSame('loadStart', $command['type']);
        self::assertArrayHasKey('settings', $command);
    }

    #[Test]
    public function a_program_gone_in_the_middle_leaves_the_write_unconfirmed(): void {
        $world = $this->world();
        $world->load();
        $world->control('loadSafe', 'LAC-TDM');
        $command = $world->command();

        $world->runOut();

        $run = $world->run();
        self::assertSame(['failed', 'unconfirmed'], [$run['state'], $run['settings']]);
        self::assertSame('TDM', $run['fallback']['title']);
        $world->reply($command);
        self::assertSame('unconfirmed', $world->run()['settings'], 'a reply after LAC\'s time changes nothing');
    }

    #[Test]
    public function an_offline_program_writes_nothing_and_loads_nothing(): void {
        $world = $this->world();
        $world->load();
        // The program stopped calling after the load file was written
        $this->loseTheProgram($world);

        [$status, $answer] = $world->control('loadSafe', 'LAC-TDM');

        // The state of the console is asked first, which already fails without the program
        self::assertSame(503, $status, json_encode($answer) ?: '');
        [$status, $answer] = $world->control('load', 'LAC-TDM');
        self::assertSame(409, $status);
        self::assertSame('notWritten', $answer['values']['fallback']['settings']);
        self::assertSame('TDM', $answer['values']['fallback']['title']);
    }

    #[Test]
    public function a_write_ahead_of_the_load_is_done_only_while_the_console_stands_by(): void {
        $world = $this->world();
        $world->state('PLAYING');
        self::assertSame('notReady', $world->prepare()['why']);
        $world->state('ARMED');
        self::assertSame('notReady', $world->prepare()['why']);
        self::assertSame([], $world->commands());
        $world->state('STANDBY');

        $answer = $world->prepare(['adjust' => ['playTime' => 7]]);

        self::assertSame([true, 'writing', 'prepare'], [$answer['prepared'], $answer['console']['state'], $answer['console']['kind']]);
        $command = $world->command();
        self::assertSame(['prepare', 'LAC-TDM', '7'], [$command['type'], $command['mode'], $command['settings']['PlayTime']]);
        self::assertArrayNotHasKey('game', $command);
        self::assertSame('busy', $world->prepare()['why'], 'one write at a time');
        $world->reply($command);
        self::assertSame('done', $world->run()['state']);
        self::assertNull($world->settingsFile(), 'a write ahead loads nothing');
    }

    #[Test]
    public function a_game_changed_after_the_write_ahead_is_loaded_with_its_own_settings(): void {
        $world = $this->world();
        $world->prepare(['adjust' => ['playTime' => 7]]);
        $world->reply($world->command());

        $world->load(['adjust' => ['playTime' => 9]]);
        $world->control('loadSafe', 'LAC-TDM');

        self::assertSame('9', $world->command()['settings']['PlayTime']);
    }

    #[Test]
    public function a_load_waits_for_the_write_ahead_and_follows_it(): void {
        $world = $this->world();
        $world->prepare();
        $prepare = $world->command();
        $world->load(['adjust' => ['playTime' => 9]]);

        [$status, $answer] = $world->control('loadSafe', 'LAC-TDM');

        self::assertSame([202, 'waiting'], [$status, $answer['values']['console']['state']]);
        self::assertSame([], $world->commands(), 'no load while a write ahead is unanswered');
        $world->reply($prepare, ['ok' => false, 'code' => 'console', 'settings' => 'notWritten']);
        $load = $world->command();
        self::assertSame(['load', '9'], [$load['type'], $load['settings']['PlayTime']]);
        $world->reply($load);
        self::assertSame(['load', 'done'], [$world->run()['kind'], $world->run()['state']]);
    }

    #[Test]
    public function a_load_behind_an_unanswered_write_ahead_goes_once_its_time_is_over(): void {
        $world = $this->world();
        $world->prepare();
        $world->command();
        $world->load();
        $world->control('loadSafe', 'LAC-TDM');
        $world->runOut();

        self::assertSame(['load', 'writing'], [$world->run()['kind'], $world->run()['state']]);
        self::assertSame('load', $world->command()['type']);
    }

    #[Test]
    public function a_load_that_waited_too_long_never_reaches_the_console(): void {
        $world = $this->world();
        $world->prepare();
        $world->command();
        $world->load();
        $world->control('loadSafe', 'LAC-TDM');
        $world->changeRun(static function (array &$slot): void {
            $slot['current']['deadline'] = 0;
            $slot['next']['requestedAt'] -= 600;
        });

        $run = $world->run();

        self::assertSame(['load', 'failed', 'notWritten'], [$run['kind'], $run['state'], $run['settings']]);
        self::assertSame([], $world->commands());
    }

    #[Test]
    public function stop_drops_the_waiting_load_although_the_program_answers_the_write_ahead_first(): void {
        $world = $this->world();
        $load = $this->waitingBehindAWriteAhead($world);

        [$status] = $world->stop();

        self::assertSame(200, $status);
        self::assertSame(['end'], array_column($world->commands(), 'type'), 'nothing is loaded behind the stop');
        $told = array_values(array_filter($world->told, static fn (array $run): bool => $run[0] === $load));
        self::assertSame(['waiting', 'failed'], array_column($told, 1), 'the page is told the load was dropped');
        self::assertSame(['prepare', 'done'], [$world->run()['kind'], $world->run()['state']]);
    }

    #[Test]
    public function stop_drops_the_waiting_load_even_when_the_program_does_not_answer_it(): void {
        $world = $this->world();
        $this->waitingBehindAWriteAhead($world);

        [$status, $answer] = $world->stop(null);

        self::assertSame([200, 'Čekající hra se nenahraje.'], [$status, $answer['message']], 'nothing else was there to stop');
        self::assertSame(['end'], array_column($world->commands(), 'type'));
        $world->answer();
        self::assertSame([], $world->commands(), 'the write ahead ended and no load follows');
    }

    #[Test]
    public function a_stop_the_console_has_nothing_for_succeeds_when_it_dropped_the_waiting_load(): void {
        $world = $this->world();
        $this->waitingBehindAWriteAhead($world);

        [$status, $answer] = $world->stop(armed: false);

        self::assertSame([200, 'Čekající hra se nenahraje.'], [$status, $answer['message'] ?? null]);
        // Now nothing waits: the refusal is shown as it always was
        [$status] = $world->stop(armed: false);
        self::assertSame(500, $status);
    }

    #[Test]
    public function a_stop_refused_while_a_load_is_at_the_console_is_an_error_although_another_waited(): void {
        $world = $this->world();
        $this->waitingBehindALoad($world);
        $world->commands();

        [$status] = $world->stop(armed: false);

        self::assertSame(500, $status);
    }

    #[Test]
    public function stop_after_the_write_ahead_ran_out_does_not_send_the_waiting_load(): void {
        $world = $this->world();
        $this->waitingBehindAWriteAhead($world);
        $world->runOut();

        $world->stop();

        self::assertSame(['end'], array_column($world->commands(), 'type'));
        self::assertSame('failed', $world->run()['state']);
    }

    #[Test]
    public function a_newer_load_waits_behind_an_unanswered_load_and_only_the_newest_is_sent(): void {
        $world = $this->world();
        $world->load(['adjust' => ['playTime' => 7]]);
        $world->control('loadSafe', 'LAC-TDM');
        $world->load(['adjust' => ['playTime' => 8]]);
        [, $second] = $world->control('loadSafe', 'LAC-TDM');
        $world->load(['adjust' => ['playTime' => 9]]);
        [$status, $third] = $world->control('loadSafe', 'LAC-TDM');

        self::assertSame([202, 'waiting', 0], [$status, $third['values']['console']['state'], $third['values']['console']['deadline']]);
        self::assertSame($third['values']['console']['id'], $world->run()['id'], 'the page shows which load waits');
        $replaced = array_values(array_filter($world->told, static fn (array $run): bool => $run[0] === $second['values']['console']['id']));
        self::assertSame(['waiting', 'failed'], array_column($replaced, 1), 'and is told of the one it replaced');

        self::assertSame('7', $world->answer()['settings']['PlayTime']);

        $run = $world->run();
        self::assertSame('writing', $run['state']);
        self::assertGreaterThan(time() + 40, $run['deadline'], 'its time runs from when it is sent');
        self::assertSame('9', $world->answer()['settings']['PlayTime']);
        self::assertSame([], $world->commands());
        self::assertSame('done', $world->run()['state']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function endsOfAWrite(): iterable {
        yield 'written' => [['ok' => true, 'settings' => 'written']];
        yield 'not written' => [['ok' => false, 'code' => 'console', 'settings' => 'notWritten']];
        yield 'not confirmed' => [['ok' => false, 'code' => 'timeout', 'settings' => 'unconfirmed']];
    }

    /**
     * @param array<string, mixed> $reply
     */
    #[Test]
    #[DataProvider('endsOfAWrite')]
    public function however_a_load_ends_the_one_that_waits_is_sent(array $reply): void {
        $world = $this->world();
        $this->waitingBehindALoad($world);

        $world->answer($reply);

        self::assertSame(['load', 'writing'], [$world->run()['kind'], $world->run()['state']]);
        self::assertSame('9', $world->answer()['settings']['PlayTime']);
    }

    #[Test]
    public function a_load_behind_a_load_that_is_never_answered_goes_once_its_time_is_over(): void {
        $world = $this->world();
        $this->waitingBehindALoad($world);
        $world->command();

        $world->runOut();

        self::assertSame(['load', 'writing'], [$world->run()['kind'], $world->run()['state']]);
        self::assertSame('9', $world->command()['settings']['PlayTime']);
    }

    #[Test]
    public function a_waiting_load_survives_a_restart_of_lac(): void {
        $world = $this->world();
        $this->waitingBehindALoad($world);

        $world->restart();
        $world->answer();

        self::assertSame('9', $world->answer()['settings']['PlayTime']);
        self::assertSame('done', $world->run()['state']);
    }

    #[Test]
    public function a_waiting_load_fails_when_its_turn_comes_and_the_program_is_gone(): void {
        $world = $this->world();
        $this->waitingBehindALoad($world);
        $this->loseTheProgram($world);

        $world->runOut();

        $run = $world->run();
        self::assertSame(['load', 'failed', 'notWritten'], [$run['kind'], $run['state'], $run['settings']]);
        self::assertSame('TDM', $run['fallback']['title']);
    }

    #[Test]
    public function an_ordinary_load_waits_behind_an_unanswered_load_instead_of_holding_its_request(): void {
        $world = $this->world();
        $world->load();
        $world->control('loadSafe', 'LAC-TDM');
        $world->load(['preset' => '13min', 'plain' => true]);

        [$status, $answer] = $world->control('loadSafe', 'TDM 13');

        self::assertSame([202, 'waiting'], [$status, $answer['values']['console']['state']]);
        $world->answer();
        $ordinary = $world->answer(['ok' => true]);
        self::assertSame(['load', 'TDM 13'], [$ordinary['type'], $ordinary['mode']]);
        self::assertArrayNotHasKey('settings', $ordinary);
        self::assertSame(['done', null], [$world->run()['state'], $world->run()['settings']]);
    }

    #[Test]
    public function a_load_behind_an_ordinary_load_in_its_request_waits_for_it(): void {
        $world = $this->world();
        $world->load(['preset' => '13min', 'plain' => true]);
        $meanwhile = [];
        $world->whileWaitingFor(AgentCommandType::LOAD, static function () use ($world, &$meanwhile): void {
            $meanwhile['page'] = $world->run();
            $meanwhile['prepare'] = $world->prepare()['why'];
            $world->load(['adjust' => ['playTime' => 9]]);
            $meanwhile['load'] = $world->control('loadSafe', 'LAC-TDM')[1]['values']['console']['state'];
        });

        [$status] = $world->answering(static fn (): array => $world->control('loadSafe', 'TDM 13'));

        self::assertSame(200, $status);
        self::assertSame(['page' => null, 'prepare' => 'busy', 'load' => 'waiting'], $meanwhile);
        self::assertSame('writing', $world->run()['state'], 'sent once the request had its answer');
    }

    #[Test]
    public function a_refused_load_leaves_a_sync_under_way_and_its_end_is_recorded(): void {
        $world = $this->world();
        $world->sync($world->plan());
        $world->forgetStyles();
        $world->load();

        // A working style no settings file was written for
        [$status, $answer] = $world->control('load', 'LAC-DM');

        self::assertSame(409, $status, json_encode($answer) ?: '');
        self::assertSame(['sync', 'writing'], [$world->run()['kind'], $world->run()['state']]);
        self::assertSame('busy', $world->prepare()['why']);
        $world->answer();
        self::assertSame(['sync', 'done'], [$world->run()['kind'], $world->run()['state']]);
    }

    #[Test]
    public function a_refused_load_drops_the_load_that_waits_and_not_the_one_under_way(): void {
        $world = $this->world();
        $this->waitingBehindALoad($world);

        [$status] = $world->control('load', 'LAC-DM');

        self::assertSame(409, $status);
        self::assertSame('writing', $world->run()['state']);
        $world->answer();
        self::assertSame([], $world->commands(), 'the staff asked for another game since');
        self::assertSame('done', $world->run()['state']);
    }

    #[Test]
    public function no_write_ahead_and_no_sync_start_while_a_load_is_unanswered(): void {
        $world = $this->world();
        $world->load();
        $world->control('loadSafe', 'LAC-TDM');

        self::assertSame('busy', $world->prepare()['why']);
        $this->expectException(ConsoleBusyException::class);
        $world->sync($world->plan());
    }

    #[Test]
    public function a_program_without_the_writer_gets_plain_styles_and_the_page_says_why(): void {
        $world = $this->world();
        $world->hello(['program']);

        [, $answer] = $world->load(['preset' => '13min']);

        self::assertSame('TDM 13', $answer['values']['mode']);
        self::assertSame(['automatic' => false, 'why' => 'noWriter', 'notRanked' => false, 'reasons' => []], $answer['values']['setup']);
        self::assertNull($world->settingsFile());
        self::assertSame('noWriter', $world->prepare()['why']);

        // Variations are never dropped by themselves
        [$status, $answer] = $world->load(['preset' => '13min', 'adjust' => ['lives' => 5]]);
        self::assertSame(409, $status);
        self::assertSame(['notWritten', 'TDM 13'], [$answer['values']['fallback']['settings'], $answer['values']['fallback']['title']]);
        self::assertSame('TDM 13', $world->meta()['mode'], 'nothing was written over the last load');
        [, $answer] = $world->load(['preset' => '13min', 'adjust' => ['lives' => 999]]);
        self::assertSame('TDM 13', $answer['values']['mode'], 'a field at its own value is no variation');
    }

    #[Test]
    public function settings_are_never_sent_to_a_program_that_lost_the_writer_after_the_load(): void {
        $world = $this->world();
        $world->load();
        $world->hello(['program']);

        [$status, $answer] = $world->control('loadSafe', 'LAC-TDM');

        self::assertSame([409, 'notWritten'], [$status, $answer['values']['fallback']['settings']]);
        self::assertSame([], $world->commands());
    }

    #[Test]
    public function nothing_is_written_while_lmxcontrol_says_it_does_not_drive(): void {
        $world = $this->world();
        DB::update('systems', ['system_ip' => '192.0.2.1'], ['id_system = %i', $world->systemId]);
        $world->load();
        // The switch in the settings still says the program, which gave the console back meanwhile
        $world->driver('listening', 'running');

        [$status, $answer] = $world->control('load', 'LAC-TDM');

        self::assertSame([409, 'notWritten'], [$status, $answer['values']['fallback']['settings']]);
        self::assertSame('noProgram', $world->prepare()['why']);
        [, $answer] = $world->load();
        self::assertSame(['TDM', 'noProgram'], [$answer['values']['mode'], $answer['values']['setup']['why']]);
        self::assertSame([], $world->commands());
    }

    #[Test]
    public function a_load_that_waited_is_not_sent_once_lmxcontrol_gave_the_console_back(): void {
        $world = $this->world();
        $world->prepare();
        $prepare = $world->command();
        $world->load();
        $world->control('loadSafe', 'LAC-TDM');
        $world->driver('givenBack', 'running');

        $world->reply($prepare);

        self::assertSame(['load', 'failed', 'notWritten'], [$world->run()['kind'], $world->run()['state'], $world->run()['settings']]);
        self::assertNotContains('load', array_column($world->commands(), 'type'));
    }

    #[Test]
    public function a_working_style_is_never_loaded_without_its_settings(): void {
        $world = $this->world();
        $world->load(['preset' => '13min', 'plain' => true]);

        [$status] = $world->control('load', 'LAC-TDM');

        self::assertSame(409, $status);
        self::assertSame([], $world->commands());
    }

    #[Test]
    public function with_automatic_off_the_named_mode_is_its_plain_style(): void {
        $world = $this->world(automatic: false);

        [, $answer] = $world->load(['preset' => '13min-mines']);

        self::assertSame('TDM 13 MINY', $answer['values']['mode']);
        self::assertSame('off', $answer['values']['setup']['why']);
        self::assertSame('13min-mines', $world->meta()['setup']['preset']);
        self::assertNull($world->settingsFile());
        [$status] = $world->answering(static fn (): array => $world->control('loadSafe', 'TDM 13 MINY'));
        self::assertSame(200, $status);
    }

    #[Test]
    public function a_console_with_its_own_styles_loads_as_before(): void {
        $world = $this->world(releaseStyles: false);
        file_put_contents($world->loadDir . '0000.settings.json', '{"style":"LAC-TDM","settings":{"PlayTime":"1"}}');

        [, $answer] = $world->load(['preset' => '13min', 'adjust' => ['lives' => 5]]);

        $mode = GameModeFactory::getById(1, ['system' => SystemType::EVO6->value]);
        self::assertSame($mode->loadName, $answer['values']['mode']);
        self::assertSame(['mode', 'music', 'group', 'groupName', 'system'], array_keys($answer['values']));
        self::assertArrayNotHasKey('setup', $world->meta());
        self::assertNull($world->settingsFile(), 'what a set up console left is removed');
        self::assertSame('evo6', $world->system()->type->value);
        [$status] = $world->answering(static fn (): array => $world->control('loadSafe', $mode->loadName));
        self::assertSame(200, $status);
        self::assertNull($world->run());
        self::assertSame('ownStyles', $world->prepare()['why']);
        self::assertSame([], $world->commands());
    }

    #[Test]
    public function an_evo5_load_knows_nothing_of_named_modes(): void {
        $this->world = new AutomaticLoadWorld();
        $loader = App::getService('gamesLoad');
        // A system of its own: a load is remembered, and the seeded one would keep it for the tests after this one
        DB::insert('systems', ['name' => 'Invented EVO-5', 'type' => 'evo5', 'game_load_dir' => $this->world->loadDir, 'active' => 1, 'default' => 0]);
        $evo5 = DB::getConnection()->getInsertId();

        try {
            $loaded = $loader->load($evo5, AutomaticLoadWorld::body() + ['preset' => '13min', 'adjust' => ['lives' => 5]]);

            self::assertNull($loaded->setup);
            self::assertArrayNotHasKey('setup', $loaded->meta);
            self::assertFileDoesNotExist($this->world->loadDir . '0000.settings.json');
            self::assertInstanceOf(Evo5GameLoader::class, App::getService(Evo5GameLoader::DI_NAME));
        } finally {
            DB::delete('systems', ['id_system = %i', $evo5]);
        }
    }

    #[Test]
    public function the_queue_hands_the_program_its_settings_as_they_are(): void {
        $queue = new RedisAgentCommandQueue(App::getServiceByType(Redis::class), App::getServiceByType(ClockInterface::class), 'lac:test:' . bin2hex(random_bytes(4)) . ':');
        $params = ['mode' => 'LAC-TDM', 'settings' => ['PlayTime' => '12', 'Lives' => '5']];

        $queue->push(1, 's', new AgentCommand('c-1', AgentCommandType::PREPARE, $params), 30);

        self::assertSame(['type' => 'prepare', 'id' => 'c-1'] + $params, $queue->drain(1, 's')[0]->toMessage());
    }

    #[Test]
    public function a_sync_is_recorded_as_lacs_only_once_the_console_confirmed_it(): void {
        $world = $this->world(releaseStyles: false);
        $world->hello();
        $plan = $world->plan();
        $titles = array_column($plan->styles, 'title');
        sort($titles);

        $world->sync($plan);
        $command = $world->command();
        self::assertSame(['sync', $plan->remove], [$command['type'], $command['remove']]);
        self::assertSame(['title', 'settings'], array_keys($command['styles'][0]));
        self::assertSame([], $world->writtenTitles(), 'sent is not written');
        $world->reply($command, ['ok' => false, 'code' => 'busy', 'settings' => 'notWritten']);
        self::assertSame([], $world->writtenTitles());

        $world->sync($world->plan());
        $world->reply($world->command());
        $written = $world->writtenTitles();
        sort($written);
        self::assertSame($titles, $written);
    }

    private function world(bool $releaseStyles = true, bool $automatic = true): AutomaticLoadWorld {
        $this->world = new AutomaticLoadWorld($releaseStyles, $automatic);
        $this->world->hello();

        return $this->world;
    }

    /** A load with a playing time of 7 is with the program, one of 9 waits */
    private function waitingBehindALoad(AutomaticLoadWorld $world): void {
        $world->load(['adjust' => ['playTime' => 7]]);
        $world->control('loadSafe', 'LAC-TDM');
        $world->load(['adjust' => ['playTime' => 9]]);
        $world->control('loadSafe', 'LAC-TDM');
    }

    /**
     * The program holds a write ahead, and a load waits for it.
     *
     * @return string Id of the waiting load's run
     */
    private function waitingBehindAWriteAhead(AutomaticLoadWorld $world): string {
        $world->prepare();
        $world->commands();
        $world->load();

        return $world->control('loadSafe', 'LAC-TDM')[1]['values']['console']['id'];
    }

    private function loseTheProgram(AutomaticLoadWorld $world): void {
        $redis = App::getServiceByType(Redis::class);
        self::assertInstanceOf(Redis::class, $redis);
        foreach ($redis->keys('lac:agent:*:connection') as $key) {
            $redis->del($key);
        }
    }
}
