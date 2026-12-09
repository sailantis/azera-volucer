<?php

declare(strict_types=1);

namespace Azera\Volucer\Grpc;

use Azera\AppContext;
use Volucer\Grpc\ServiceDispatcher;

/**
 * Loads the application's gRPC service registrations.
 *
 * The SDK's {@see \Volucer\Grpc\ServiceRegistry} reads `grpc-services.php` from the project root.
 * This does not require a container because the dispatcher provides the resolver that builds
 * handlers. Azera configures the dispatcher with a resolver that uses {@see AppContext}; failures
 * are sent to the application's logger.
 *
 * The project-root file returns a callable that receives the {@see ServiceDispatcher}:
 *
 *     <?php
 *     use Volucer\Grpc\ServiceDispatcher;
 *
 *     return static function (ServiceDispatcher $rpc): void {
 *         $rpc->service('greeter.Greeter', \App\Grpc\GreeterService::class);
 *     };
 */
final class ServiceRegistry
{
    /** The file an application puts its registrations in, relative to the project root. */
    public const FILE = \Volucer\Grpc\ServiceRegistry::FILE;

    /**
     * Build a dispatcher with the project's services registered.
     *
     * If no registration file exists, the dispatcher has no registered services and responds to
     * calls with `UNIMPLEMENTED`. This allows a worker serving both protocols to run without a
     * gRPC registration file.
     *
     * @param string $projectRoot Absolute path to the application root, the directory holding composer.json.
     */
    public static function load(AppContext $context, string $projectRoot): ServiceDispatcher
    {
        return \Volucer\Grpc\ServiceRegistry::load(GrpcDispatcher::create($context), $projectRoot);
    }
}
