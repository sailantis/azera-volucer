<?php

declare(strict_types=1);

namespace Azera\Volucer\Grpc;

use Azera\AppContext;
use Azera\Db\DatabaseManager;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Base class for gRPC service handlers.
 *
 * The same shape as {@see \Azera\Core\Controller}, for the same reason: a handler
 * resolved from the container gets its dependencies through the constructor, and
 * these helpers are for the persistent services a method reaches for while it
 * runs — a database handle, the cache, the logger.
 *
 * Handlers do not have to extend this. A class with the right methods registered
 * on the {@see \Volucer\Grpc\ServiceDispatcher} works as well.
 */
abstract class Service
{
    /**
     * Get the current AppContext instance.
     */
    public function context(): AppContext
    {
        return AppContext::instance();
    }

    /**
     * Get a service from the context by class name.
     *
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function resolve(string $id): object
    {
        return $this->context()->get($id);
    }

    /**
     * Get the database manager for persistence access.
     */
    public function db(): DatabaseManager
    {
        return $this->context()->dbManager();
    }

    /**
     * Get the cache service.
     */
    public function cache(): CacheInterface
    {
        return $this->context()->cache();
    }

    /**
     * Get the logger.
     */
    public function logger(): LoggerInterface
    {
        return $this->context()->logger();
    }

    /**
     * Get the event dispatcher.
     */
    public function events(): EventDispatcherInterface
    {
        return $this->context()->events();
    }
}
