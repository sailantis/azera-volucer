<?php

declare(strict_types=1);

namespace Azera\Volucer\Grpc;

use Azera\AppContext;
use Volucer\Grpc\ServiceDispatcher;

/**
 * The SDK's dispatcher, wired to the Azera container.
 *
 * The dispatcher itself is framework-agnostic: it knows how to frame a message
 * and how to turn a thrown exception into a status code, but not how to build a
 * handler or where to report an unexpected failure. This wires those two seams to
 * Azera — handlers are resolved through the {@see AppContext} container, and
 * failures go to the application's logger.
 */
final class GrpcDispatcher
{
    /**
     * Build a dispatcher that resolves handler classes through the container.
     */
    public static function create(AppContext $context): ServiceDispatcher
    {
        return new ServiceDispatcher(
            static fn (string $class): object => $context->get($class),
            static function (string $message, \Throwable $exception) use ($context): void {
                $context->logger()->error($message, ['exception' => $exception]);
            },
        );
    }
}
