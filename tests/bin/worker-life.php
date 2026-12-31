<?php

declare(strict_types=1);
use App\Gate\Models\GateScreenModel;
use App\Gate\Screens\TimerScreen;
use App\Gate\Settings\TimerSettings;
use Symfony\Component\Yaml\Yaml;

/*
 * What a long-lived HTTP worker keeps between requests. The HTTP client of tests/bin/worker-life.sh, which runs
 * RoadRunner and its services; this script only sends requests.
 *
 * Usage: php tests/bin/worker-life.php config <http max_jobs> <port base>   writes rr.test.yaml from .rr.yaml
 *        php tests/bin/worker-life.php seed                                 what the sequence needs of the database
 *        php tests/bin/worker-life.php sequence <base url> <output dir>     one file for every answer
 *        php tests/bin/worker-life.php soak <base url> <requests> <rr pid>  statuses and memory of the worker
 *
 * `sequence` mixes languages, two sessions, writes, reads, errors, games imported by a job and changed settings. Its
 * answers from one worker that lives through all of it must be byte for byte those of a worker per request, apart
 * from what depends on the clock or is drawn at random.
 */

const ROOT_DIR = __DIR__ . '/../../';

/** The result files the sequence imports: the first before it starts, the others by the job worker in the middle */
const GAMES = [
    'evo5-0504011-0019_archive-tucnaci-valky.game',
    'evo5-0504011-0020_archive-1-team-default.game',
    'evo5-0504014-0025_archive-3-team-zakladny-mz.game',
];

exit(match ($argv[1] ?? '') {
    'config'   => writeConfig((int) $argv[2], (int) $argv[3]),
    'seed'     => seed(),
    'sequence' => sequence(rtrim($argv[2], '/'), $argv[3]),
    'soak'     => soak(rtrim($argv[2], '/'), (int) $argv[3], (int) $argv[4]),
    default    => fail('Unknown command; see the top of tests/bin/worker-life.php'),
});

function fail(string $message): never {
    fwrite(STDERR, 'worker-life: ' . $message . PHP_EOL);
    exit(1);
}

/**
 * The shipped .rr.yaml with one worker in each pool, ports of its own and without the scheduler processes (they would
 * import results on their own).
 */
function writeConfig(int $maxJobs, int $port): int {
    require ROOT_DIR . 'vendor/autoload.php';
    $config = Yaml::parseFile(ROOT_DIR . '.rr.yaml');
    unset($config['service']);
    foreach (['http', 'jobs'] as $pool) {
        unset($config[$pool]['pool']['dynamic_allocator']);
        $config[$pool]['pool']['num_workers'] = 1;
        $config[$pool]['pool']['max_jobs'] = $maxJobs;
    }
    $config['http']['address'] = '127.0.0.1:' . $port;
    $config['http']['fcgi']['address'] = 'tcp://127.0.0.1:' . ($port + 1);
    $config['status']['address'] = '127.0.0.1:' . ($port + 2);
    $config['metrics']['address'] = '127.0.0.1:' . ($port + 3);
    $config['rpc']['listen'] = 'tcp://127.0.0.1:' . ($port + 4);
    $config['server']['command'] = PHP_BINARY . ' psr-worker.php';
    file_put_contents(ROOT_DIR . 'rr.test.yaml', Yaml::dump($config, 8));
    return 0;
}

/**
 * The idle gate shows one screen after another by the clock; the answers of two runs are compared, so the first one
 * stays.
 */
function seed(): int {
    require ROOT_DIR . 'include/load.php';
    $timers = GateScreenModel::query()
        ->where('[screen_serialized] = %s', TimerScreen::getDiKey())
        ->get();
    foreach ($timers as $timer) {
        $settings = $timer->getSettings();
        assert($settings instanceof TimerSettings);
        $timer->setSettings(new TimerSettings($settings->children, PHP_INT_MAX >> 1));
        $timer->save() || fail('Cannot save the gate timer');
    }
    return count($timers) > 0 ? 0 : fail('The installed database has no gate timer');
}

/**
 * A browser: its cookies and the headers it always sends.
 */
final class Browser
{
    /** @var array<string, string> */
    public array $cookies = [];

    /**
     * @param list<string> $headers
     */
    public function __construct(
        private readonly string $base,
        private readonly array  $headers = [],
    ) {
    }

    /**
     * @param array<string, mixed>|null $form    Sent as a form
     * @param list<string>              $headers
     *
     * @return array{status: int, headers: list<string>, body: string}
     */
    public function request(string $method, string $path, ?array $form = null, array $headers = []): array {
        $curl = curl_init($this->base . $path);
        $received = [];
        $cookies = [];
        foreach ($this->cookies as $name => $value) {
            $cookies[] = $name . '=' . $value;
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_COOKIE         => implode('; ', $cookies),
            CURLOPT_HTTPHEADER     => [...$this->headers, ...$headers, 'Expect:'],
            CURLOPT_HEADERFUNCTION => function (\CurlHandle $curl, string $line) use (&$received): int {
                if (str_contains($line, ':')) {
                    $received[] = trim($line);
                }
                return strlen($line);
            },
        ]);
        if ($form !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        foreach ($received as $line) {
            if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $line, $match) === 1) {
                $this->cookies[$match[1]] = $match[2];
            }
        }
        return ['status' => $status, 'headers' => $received, 'body' => is_string($body) ? $body : ''];
    }
}

/**
 * @param array{status: int, headers: list<string>, body: string} $response
 */
function normalise(array $response): string {
    static $codes = [];
    $headers = [];
    foreach ($response['headers'] as $header) {
        // The server sends these; their value is the clock and the length of what is normalised below
        if (preg_match('/^(Date|Content-Length|Transfer-Encoding):/i', $header) !== 1) {
            // How long the gate waits to reload counts down with the clock
            $headers[] = preg_replace('/^(X-Reload-Time): .*/i', '$1: <seconds>', $header);
        }
    }
    sort($headers);
    $today = date('Y-m-d');
    $text = $response['status'] . "\n" . implode("\n", $headers) . "\n\n" . $response['body'];
    $text = preg_replace(
        [
            // The gate's tips are drawn at random
            '/let reloadTimer = -?\d+;/',
            '/let tips = \[.*?\];/s',
            '/Tip #\d+: [^<"]*/',
            '/\b[0-9a-f]{64}\b/',
            '/Expires=[^;\n]+/',
            '/' . $today . '([T ]|\\\\u0020)\d\d:\d\d(:\d\d(\.\d+)?)?([+-]\d\d:?\d\d|Z)?/',
            '/' . date('j\.\s?n\.\s?Y') . '\s+\d\d?:\d\d(:\d\d)?/',
            '/\b1[78]\d{8}(\.\d+)?\b/',
        ],
        ['let reloadTimer = <seconds>;', 'let tips = <random>;', '<tip>', '<hex64>', 'Expires=<time>', '<now>', '<now>', '<time>'],
        $text,
    ) ?? fail('Cannot normalise an answer');
    // Game codes are drawn when a game is imported: named by the order they appear in
    return preg_replace_callback(
        '/\bg[0-9a-f]{13}\b/',
        static function (array $match) use (&$codes): string {
            return $codes[$match[0]] ??= '<game' . (count($codes) + 1) . '>';
        },
        $text,
    ) ?? fail('Cannot normalise an answer');
}

/** @return list<string> Codes of the imported games, oldest import first */
function importedGames(\Browser $browser): array {
    $games = json_decode($browser->request('GET', '/api/games')['body'], true);
    if ( ! is_array($games)) {
        return [];
    }
    usort($games, static fn (array $a, array $b): int => $a['id_game'] <=> $b['id_game']);
    return array_column($games, 'code');
}

/**
 * Puts a result file into the watched directory and lets the job worker import it.
 *
 * @return list<string> Codes of the games imported so far
 */
function importByJob(string $base, int $index): array {
    if ( ! copy(ROOT_DIR . 'tests/Golden/games/' . GAMES[$index], ROOT_DIR . 'lmx/results/' . GAMES[$index])) {
        fail('Cannot copy a result file');
    }
    $browser = new \Browser($base);
    $browser->request('POST', '/api/results/import', ['dir' => 'lmx/results/']);
    for ($i = 0; $i < 300; $i++) {
        $codes = importedGames($browser);
        if (count($codes) > $index) {
            // The job that precaches the game follows the import
            usleep(1_500_000);
            return $codes;
        }
        usleep(100_000);
    }
    fail('The job worker did not import ' . GAMES[$index]);
}

function sequence(string $base, string $output): int {
    if ( ! is_dir($output) && ! mkdir($output, 0777, true)) {
        fail('Cannot create ' . $output);
    }
    $a = new \Browser($base);
    $a->cookies['lang'] = 'cs_CZ';
    $b = new \Browser($base);
    $b->cookies['lang'] = 'en_US';
    $c = new \Browser($base, ['Accept-Language: de-DE,de;q=0.9']);
    $browsers = ['A' => $a, 'B' => $b, 'C' => $c];
    $number = 0;
    $send = static function (
        string $session,
        string $method,
        string $path,
        ?array $form = null,
        array  $headers = ['Accept: text/html,*/*'],
    ) use (&$number, $browsers, $output): array {
        $response = $browsers[$session]->request($method, $path, $form, array_values($headers));
        $slug = preg_replace(['/g[0-9a-f]{13}/', '/[^a-z0-9]+/i'], ['game', '_'], $path) ?? fail('Cannot name ' . $path);
        $name = sprintf('%03d-%s-%s-%s', ++$number, $session, $method, trim($slug, '_'));
        file_put_contents($output . '/' . substr($name, 0, 120) . '.txt', normalise($response));
        return $response;
    };
    $json = ['Accept: application/json'];
    $ajax = ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'];

    $codes = importByJob($base, 0);
    $first = $codes[0];

    // Languages one after another, with error pages between them
    foreach (['A', 'B', 'C'] as $session) {
        foreach (['/', '/results', '/list', '/settings', '/gate'] as $path) {
            $send($session, 'GET', $path);
        }
    }
    $send('A', 'GET', '/settings/gate');
    $send('B', 'GET', '/nothing-here');
    $send('B', 'GET', '/settings/gate');
    $send('A', 'GET', '/nothing-here');
    $send('C', 'GET', '/nothing-here', null, $json);
    $send('A', 'DELETE', '/list');
    $send('B', 'GET', '/settings/print');
    $send('A', 'GET', '/settings/print');
    $send('B', 'GET', '/results/' . $first);
    $send('A', 'GET', '/results/' . $first);
    $send('A', 'GET', '/results/' . $first . '/print/cs_CZ/1/1/graphical/html');
    $send('B', 'GET', '/api/games/' . $first, null, $json);
    $send('B', 'GET', '/api/games/' . $first . '/highlights', null, $json);
    $send('A', 'GET', '/api/live/1', null, $json);
    $send('A', 'GET', '/api/results-hiding', null, $json);

    // Writes of one session, read by both
    $send('A', 'POST', '/settings', ['lmx_ip' => '10.0.0.7', 'gates_ips' => '10.0.0.8, 10.0.0.9']);
    $send('B', 'GET', '/settings');
    $send('A', 'GET', '/settings');
    $send('A', 'POST', '/api/pricegroups', ['name' => 'Adults', 'price' => '150'], $json);
    $send('B', 'GET', '/api/pricegroups/', null, $json);
    $send('A', 'POST', '/api/pricegroups/1', ['name' => 'Children', 'price' => '90'], $json);
    $send('B', 'GET', '/api/pricegroups/1', null, $json);
    $send('A', 'DELETE', '/api/pricegroups/1', null, $json);
    $send('B', 'GET', '/api/pricegroups/', null, $json);
    $send('A', 'POST', '/api/results-hiding', ['mode' => 'games', 'value' => '3'], $json);
    $send('B', 'GET', '/api/results-hiding', null, $json);
    $send('B', 'GET', '/gate');
    $send('A', 'POST', '/api/results-hiding/show', [], $json);

    // Errors in the middle of the work: a TypeError after something was saved, refused input, unknown records
    $send('A', 'POST', '/settings', ['lmx_ip' => '10.0.0.11', 'gates_ips' => ['broken']]);
    $send('A', 'GET', '/settings');
    $send('B', 'GET', '/api/logs/download?date=nonsense', null, $json);
    $send('A', 'POST', '/api/results/import', [], $json);
    $send('B', 'GET', '/api/games/unknown-code', null, $json);
    $send('A', 'GET', '/api/pricegroups/999', null, $json);
    $send('B', 'GET', '/results/unknown-code');
    file_put_contents(ROOT_DIR . 'logs/probe-2000-01-01.log', "one line\n");
    $send('A', 'GET', '/api/logs/download?log=probe&date=2000-01-01', null, $json);
    $send('A', 'GET', '/');

    // A game imported by the job worker between two requests
    $second = importByJob($base, 1)[1];
    $send('A', 'GET', '/results');
    $send('B', 'GET', '/list');
    $send('A', 'GET', '/api/games', null, $json);
    $send('B', 'GET', '/results/' . $second);
    $send('A', 'GET', '/api/games/' . $second . '/highlights', null, $json);
    $send('B', 'GET', '/gate');
    $send('A', 'GET', '/');

    // Settings changed, then read by the other session
    $send('B', 'POST', '/settings', ['primary_color' => '#aa0000', 'secondary_color' => '#00aa00'], $ajax);
    $send('A', 'GET', '/');
    $send('A', 'GET', '/settings');
    $send('A', 'GET', '/dist/theme.css?changed=1', null, []);
    $send('A', 'POST', '/settings/gate', ['timer_offset' => '12', 'timer_show' => '7'], $ajax);
    $send('B', 'GET', '/settings/gate');
    $send('B', 'GET', '/gate');
    $send('A', 'PUT', '/api/debug/incrementCache', null, $json);
    $send('B', 'GET', '/');
    $send('B', 'GET', '/settings');
    $send('A', 'GET', '/lang/de_DE?redirect=/', null, []);
    $send('A', 'GET', '/');
    $send('B', 'GET', '/');
    $send('A', 'GET', '/lang/cs_CZ?redirect=/', null, []);
    $send('A', 'GET', '/settings');

    // The second import of the same job worker, after the settings changed
    $third = importByJob($base, 2)[2];
    $send('B', 'GET', '/results');
    $send('A', 'GET', '/results/' . $third);
    $send('C', 'GET', '/list');
    $send('A', 'GET', '/api/games', null, $json);

    echo $number . " answers\n";
    return 0;
}

/** @return array<int, float> Resident memory in MB of RoadRunner's PHP workers, the HTTP one and the job one */
function workerMemory(int $rrPid): array {
    $rows = [];
    exec('ps -axo pid=,ppid=,rss=,command=', $lines);
    foreach ($lines as $line) {
        [$pid, $ppid, $rss, $command] = preg_split('/\s+/', trim($line), 4) + [3 => ''];
        if ((int) $ppid === $rrPid && str_contains($command, 'psr-worker.php')) {
            $rows[(int) $pid] = round($rss / 1024, 1);
        }
    }
    ksort($rows);
    return $rows;
}

/**
 * A mix of pages, API reads, writes and errors, many times over. Reports the statuses that differ from the first
 * answer of the same request, the memory of the workers, and (with WORKER_LIFE_RESTART_DB or _REDIS set to a command)
 * how the workers answer after the service is restarted.
 */
function soak(string $base, int $requests, int $rrPid): int {
    $a = new \Browser($base);
    $a->cookies['lang'] = 'cs_CZ';
    $b = new \Browser($base);
    $b->cookies['lang'] = 'en_US';
    $codes = importedGames($a);
    $game = $codes[0] ?? fail('Import a game first: run the sequence');
    $mix = [
        ['GET', '/'], ['GET', '/results'], ['GET', '/list'], ['GET', '/settings'], ['GET', '/gate'],
        ['GET', '/settings/gate'], ['GET', '/settings/print'], ['GET', '/results/' . $game],
        ['GET', '/results/' . $game . '/print/cs_CZ/1/1/graphical/html'], ['GET', '/api/games'],
        ['GET', '/api/games/' . $game], ['GET', '/api/games/' . $game . '/highlights'], ['GET', '/api/live/1'],
        ['GET', '/api/results-hiding'], ['GET', '/api/pricegroups/'], ['GET', '/nothing-here'], ['DELETE', '/list'],
        ['GET', '/api/logs/download?date=nonsense'], ['POST', '/api/results/import'], ['GET', '/api/games/unknown-code'],
        ['POST', '/settings', ['lmx_ip' => '10.0.0.7']], ['POST', '/api/results-hiding', ['mode' => 'games', 'value' => '3']],
        ['POST', '/api/results-hiding/show', []], ['POST', '/api/results/import', ['dir' => 'lmx/results/']],
        ['POST', '/api/tasks/highlights', ['game' => $game]], ['POST', '/api/tasks/precache', ['game' => $game]],
    ];
    // New games for the job worker on the way, a hundred requests apart
    $newGames = glob(ROOT_DIR . 'tests/Golden/games/*.game') ?: [];
    $restarts = array_filter([
        (int) ($requests / 3)     => getenv('WORKER_LIFE_RESTART_DB') ?: null,
        (int) ($requests * 2 / 3) => getenv('WORKER_LIFE_RESTART_REDIS') ?: null,
    ]);
    $expected = [];
    $unexpected = [];
    $restarted = null;
    $start = microtime(true);
    mt_srand(7);
    for ($i = 0; $i < $requests; $i++) {
        if (isset($restarts[$i])) {
            exec('(' . $restarts[$i] . ') >/dev/null 2>&1', result_code: $code);
            $code === 0 || fail('Restart failed: ' . $restarts[$i]);
            $restarted = $i;
            echo "request {$i}: restarted with `{$restarts[$i]}`\n";
        }
        if ($i % 100 === 99 && $newGames !== []) {
            $file = array_shift($newGames);
            copy($file, ROOT_DIR . 'lmx/results/' . basename($file));
            $a->request('POST', '/api/results/import', ['dir' => 'lmx/results/']);
        }
        // Every request once first, so that its usual status is known before anything is restarted
        $index = $i < count($mix) ? $i : mt_rand(0, count($mix) - 1);
        [$method, $path] = $mix[$index];
        $browser = $i % 2 === 0 ? $a : $b;
        $status = $browser->request($method, $path, $mix[$index][2] ?? null, ['Accept: text/html,*/*'])['status'];
        $expected[$index] ??= $status;
        if ($status !== $expected[$index]) {
            $unexpected[] = sprintf(
                'request %d%s: %s %s answered %d, not %d',
                $i,
                $restarted === null ? '' : ' (' . ($i - $restarted) . ' after a restart)',
                $method,
                $path,
                $status,
                $expected[$index],
            );
        }
        if ($i % (int) max(1, $requests / 20) === 0 || $i === $requests - 1) {
            echo 'request ' . $i . ': worker RSS MB ' . json_encode(workerMemory($rrPid)) . "\n";
        }
    }
    sleep(2);
    printf("%d requests in %.1f s, %d unexpected statuses\n", $requests, microtime(true) - $start, count($unexpected));
    echo 'games imported: ' . count(importedGames($a)) . ', worker RSS MB ' . json_encode(workerMemory($rrPid)) . "\n";
    echo implode("\n", array_slice($unexpected, 0, 40)) . ($unexpected === [] ? '' : "\n");
    echo 'statuses: ' . json_encode(array_count_values($expected)) . "\n";
    return $unexpected === [] ? 0 : 2;
}
