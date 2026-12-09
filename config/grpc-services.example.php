<?php

/**
 * Application gRPC service registrations.
 *
 * This optional file lives in your application root and is loaded once when
 * the volucer worker boots. Return a callable that registers your services.
 *
 * The service name is the first segment of the call path: a call for
 * `greeter.Greeter/SayHello` arrives as `/greeter.Greeter/SayHello`, so the name
 * here is `greeter.Greeter` — the `.proto` file's `package` plus `service`.
 *
 * Handlers may be given as a class name (auto-wired via the Azera AppContext DI
 * container) or as an object instance. An application with no gRPC services can
 * omit this file entirely; every call is then answered `UNIMPLEMENTED`.
 *
 * Volucer must also be told which services this backend may serve — list them in
 * `grpc_services`, point `grpc_proto` at your `.proto` files, or set
 * `grpc_serve_any = true` — or the call is refused before a worker sees it.
 */

use Volucer\Grpc\ServiceDispatcher;

return static function (ServiceDispatcher $rpc): void {
    // Example — uncomment and adapt to your generated services:
    //
    // $rpc->service(
    //     'greeter.Greeter',
    //     \App\Grpc\GreeterService::class,
    // );
};
