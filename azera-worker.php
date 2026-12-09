<?php

declare(strict_types=1);

/**
 * volucer worker entry point for an Azera application.
 *
 * Point a `kind = "worker"` backend at this file:
 *
 *     [backends.app]
 *     kind = "worker"
 *     command = "php vendor/sailantis/azera-volucer/azera-worker.php"
 *
 * The application is booted once and then stays resident, serving every request
 * from the same process. Per-request state is reset by the worker loop after
 * each request, so nothing leaks from one request into the next.
 *
 * An application does not need to change this file. To customise the worker —
 * one-time setup that needs the booted container — put a `volucer-worker.php` in
 * the project root that returns a callable:
 *
 *     <?php
 *     return static function (AppContext $ctx): void {
 *         session_name('_s');
 *     };
 *
 * The callable receives the booted AppContext and runs before the first request,
 * so it is the right place for process-wide settings such as the session cookie
 * name or a header-validation switch.
 *
 * A 404 page is *not* configured here. Register a
 * `Azera\Core\NotFoundHandlerInterface` on the context in your application's
 * bootstrap instead: the same handler then serves the FPM entry point and every
 * worker, rather than each entry point carrying its own copy.
 */

use Azera\Volucer\Grpc\ServiceRegistry;
use Azera\Volucer\Grpc\VolucerGrpcWorker;
use Azera\Volucer\Http\VolucerHttpWorker;
use Azera\Volucer\WorkerBootstrap;

// The worker is started by the server with the application as its working
// directory, so that is the project root unless it is overridden.
$projectRoot = getenv('AZERA_PROJECT_ROOT') ?: getcwd();
if (!is_string($projectRoot) || $projectRoot === '') {
    throw new RuntimeException('Could not determine the application root.');
}

/** @var string $autoload */
$autoload = $projectRoot . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException(
        'No vendor/autoload.php in ' . $projectRoot
            . '. Set AZERA_PROJECT_ROOT, or run composer install there.'
    );
}
require $autoload;

// ---------------------------------------------------------------------------
// 1. Boot the application once, for the life of the worker
// ---------------------------------------------------------------------------
$context = WorkerBootstrap::boot($projectRoot);

// dd() would otherwise exit the worker and take every request behind it with
// it; in halt mode it becomes a 500 carrying the dump.
WorkerBootstrap::enableDumpHalt($context);

// ---------------------------------------------------------------------------
// 2. Application-specific worker configuration, if it wants any
// ---------------------------------------------------------------------------
$customise = $projectRoot . '/volucer-worker.php';

if (is_file($customise)) {
    /** @var mixed $callable */
    $callable = require $customise;

    if (!is_callable($callable)) {
        throw new RuntimeException('volucer-worker.php must return a callable.');
    }

    $callable($context);
}

// ---------------------------------------------------------------------------
// 3. Serve HTTP and gRPC from the same process
//
// Volucer tells the two apart by content type, so both handlers are registered
// and the HTTP loop owns the read side. gRPC services come from the project's
// `grpc-services.php`; an application that has none still works, and every call
// is then answered `UNIMPLEMENTED`.
//
// The backend must also be told which services it may serve — `grpc_services`,
// `grpc_proto` or `grpc_serve_any` in the backend's table — or Volucer refuses
// the call before a worker is involved.
// ---------------------------------------------------------------------------
$worker = new VolucerHttpWorker(
    $context,
    $context->router(),
    $context->dispatcher(),
    grpc: new VolucerGrpcWorker($context, ServiceRegistry::load($context, $projectRoot)),
);

$worker->run();
