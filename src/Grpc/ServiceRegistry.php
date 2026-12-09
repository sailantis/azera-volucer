<?php

declare(strict_types=1);

namespace Azera\Volucer\Grpc;

use Azera\AppContext;
use Volucer\Grpc\ServiceDispatcher;

/**
 * Loads the application's gRPC service registrations.
 *
 * The registrations live in a file in the project root, `grpc-services.php`,
 * which returns a callable receiving the {@see ServiceDispatcher} — the same
 * convention the HTTP half uses for `volucer-worker.php`, and the same one
 * `azera-roadrunner` uses:
 *
 *     <?php
 *     use Volucer\Grpc\ServiceDispatcher;
 *
 *     return static function (ServiceDispatcher $rpc): void {
 *         $rpc->service('greeter.Greeter', \App\Grpc\GreeterService::class);
 *     };
 *
 * The service name is the first segment of a call path, so it is the name the
 * `.proto` file's `package` plus `service` produce.
 */
final class ServiceRegistry
{
    /** The file an application puts its registrations in, relative to the project root. */
    public const FILE = 'grpc-services.php';

    /**
     * Build a dispatcher with the project's services registered.
     *
     * Handlers are resolved through the application's container, and unexpected
     * failures are reported to the application's logger.
     *
     * A project with no registration file gets a dispatcher with nothing in it:
     * every call is then `UNIMPLEMENTED`, which is the truthful answer for an
     * application that has no gRPC services, and it means a worker serving both
     * protocols does not need the file to exist.
     *
     * @param string $projectRoot Absolute path to the application root, the directory holding composer.json.
     */
    public static function load(AppContext $context, string $projectRoot): ServiceDispatcher
    {
        $dispatcher = GrpcDispatcher::create($context);

        $file = $projectRoot . '/' . self::FILE;

        if (!is_file($file)) {
            return $dispatcher;
        }

        /** @var mixed $registrations */
        $registrations = require $file;

        if (!is_callable($registrations)) {
            throw new \RuntimeException(self::FILE . ' must return a callable.');
        }

        $registrations($dispatcher);

        return $dispatcher;
    }
}
