<?php

declare(strict_types=1);

namespace App\Core\Workers;

use Spiral\Goridge\RPC\AsyncRPCInterface;

/**
 * The RoadRunner pools of PHP workers, to replace their workers with new ones.
 */
final readonly class WorkerPools
{
    public function __construct(private AsyncRPCInterface $rpc) {
    }

    /**
     * Every worker of every pool is replaced; the one asking finishes its request.
     */
    public function restart(): void {
        /** @var string[] $pools */
        $pools = $this->rpc->call('resetter.List', true);
        foreach ($pools as $pool) {
            $this->rpc->callIgnoreResponse('resetter.Reset', $pool);
        }
    }
}
