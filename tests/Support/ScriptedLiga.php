<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\App;
use App\Groups\Application\GroupSync;
use App\Groups\Application\PhoneJoin;
use App\Groups\Application\TabletAccounts;
use App\Services\LaserLiga\LigaApi;
use App\Services\LaserLiga\PlayerProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Serializer\Serializer;
use Tests\Mocks\GuzzleFactoryMock;

use function assert;

/** A LaserLiga that answers what the test queued and keeps what it was sent; without an answer it cannot be reached */
final class ScriptedLiga
{
    /** @var list<array{0:int,1:mixed}> */
    public array $answers = [];

    /** @var list<string> The bodies of all requests as they were sent */
    public array $bodies = [];

    /** @var list<array{method:string,path:string,body:mixed,key:string}> */
    public array $requests = [];

    private function __construct(private readonly LigaApi $previous) {
    }

    public static function start(): self {
        $previous = App::getService('liga');
        assert($previous instanceof LigaApi);
        $liga = new self($previous);
        $client = new Client([
            'handler'  => HandlerStack::create($liga->handle(...)),
            'base_uri' => 'http://liga.test/api/',
            'headers'  => ['Authorization' => 'Bearer arena-key'],
        ]);
        $serializer = App::getService('symfony.serializer');
        $metrics = App::getServiceByType(Metrics::class);
        assert($serializer instanceof Serializer && $metrics instanceof Metrics);
        self::install(new LigaApi('http://liga.test/', 'arena-key', $metrics, $serializer, new GuzzleFactoryMock($client)));

        return $liga;
    }

    public function stop(): void {
        self::install($this->previous);
    }

    public function answer(int $status, mixed $body): void {
        $this->answers[] = [$status, $body];
    }

    /** @return list<array{method:string,path:string,body:mixed,key:string}> Since the last call */
    public function take(): array {
        $requests = $this->requests;
        $this->requests = [];

        return $requests;
    }

    private function handle(RequestInterface $request): PromiseInterface {
        $body = (string) $request->getBody();
        $this->bodies[] = $body;
        $this->requests[] = [
            'method' => $request->getMethod(),
            'path'   => substr($request->getUri()->getPath(), strlen('/api/')),
            'body'   => $body === '' ? null : json_decode($body, true, flags: JSON_THROW_ON_ERROR),
            'key'    => $request->getHeaderLine('Authorization'),
        ];
        [$status, $answer] = array_shift($this->answers)
            ?? throw new ConnectException('No internet', $request);

        return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], json_encode($answer, JSON_THROW_ON_ERROR)));
    }

    private static function install(LigaApi $api): void {
        $container = App::getContainer();
        $container->removeService('liga');
        $container->addService('liga', $api);
        LigaApi::$instance = $api;
        foreach ([PlayerProvider::class, TabletAccounts::class, PhoneJoin::class, GroupSync::class] as $class) {
            foreach ($container->findByType($class) as $name) {
                $container->removeService($name);
            }
        }
    }
}
