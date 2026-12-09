# azera-volucer

Application-server adapter for running [Azera](https://github.com/Sailantis/azera-framework) on
[Volucer](https://github.com/sailantis/volucer), a Rust application server. Volucer runs persistent
PHP workers, so the application boots **once** and reuses database, cache, and queue connections
across requests. Azera's router, dispatcher, dependency injection container, and middleware pipeline
work as they do under PHP-FPM.

This package supports **HTTP and gRPC**. It builds on
[`sailantis/volucer-worker`](https://github.com/sailantis/volucer-php-sdk), which implements Volucer's
worker protocol; this package integrates it with Azera.

---

## Installation

```bash
composer require sailantis/azera-volucer
```

> Requires PHP >= 8.2, `sailantis/azera-framework`, and the `volucer` binary.
> gRPC also requires a protobuf runtime; see [gRPC](#grpc).

---

## Quick start

Configure a `worker` backend to use the package's entry point:

```toml
default_backend = "app"

[server]
http = "0.0.0.0:8001"
document_root = "/srv/app/public"
front_controller = "index.php"

[backends.app]
kind = "worker"
command = "php vendor/sailantis/azera-volucer/azera-worker.php"
workers = 4
```

Start the server; existing routes, controllers, middleware, and templates run as before:

```bash
volucer serve
```

Volucer serves static files from `document_root` and sends other requests to the worker. The
deployment layout can match nginx with PHP-FPM. PHP command-line flags are not required; see
[Sessions](#sessions).

---

## How it works

Volucer starts worker processes and exchanges framed messages with them over stdin/stdout. Each worker
boots the application once and handles subsequent requests in the same process:

```text
volucer (Rust)
└── HTTP listener
    └── worker protocol (stdin/stdout)
        └── azera-worker.php
            ├── WorkerBootstrap::boot() (once)
            ├── HTTP request (per request)
            │   ├── VolucerHttpWorker::run()
            │   ├── Volucer\Session::begin()
            │   ├── VolucerToAzeraRequest
            │   ├── Router → Dispatcher → Controller
            │   └── clearRequestScope()
            └── gRPC call (per call)
                ├── VolucerGrpcWorker
                ├── ServiceDispatcher::handle()
                ├── unframe → parse → handler → frame
                └── clearRequestScope()
```

The framework's request pipeline is the same as under FPM. This adapter also provides the request and
response handling normally supplied by a SAPI:

- **Request body.** Worker stdin carries protocol frames, not the HTTP body. The adapter passes the
  body to Azera explicitly rather than reading `php://input`.
- **`$_POST`.** The worker populates form data from the request body and effective content type, keeping
  `Request::post()` and `input()` consistent with FPM.
- **Cookies and sessions.** The session ID is read from the request's `Cookie` header, and a new
  session's `Set-Cookie` header is added to the response. See [Sessions](#sessions).

---

## gRPC

Volucer serves HTTP and gRPC from one process, identifying gRPC calls by their
`content-type` (`application/grpc…`).

The protobuf runtime is an **optional** dependency. Install it when serving gRPC:

```bash
composer require google/protobuf
```

Volucer routes calls by path (`/pkg.Service/Method`), forwards the framed message,
and relays `grpc-status` and `grpc-message` as response trailers. The SDK's
`Volucer\Grpc\ServiceDispatcher` decodes the request, invokes the matching handler,
and frames the reply. Handlers use protobuf message classes:

```php
<?php
namespace App\Grpc;

use Volucer\Grpc\Context;
use Azera\Volucer\Grpc\Service;
use GRPC\Greeter\HelloReply;
use GRPC\Greeter\HelloRequest;

class GreeterService extends Service
{
    public function SayHello(Context $ctx, HelloRequest $in): HelloReply
    {
        return new HelloReply(['message' => 'Hello ' . $in->getName() . '!']);
    }
}
```

A handler method must be public and use the signature `(Context $ctx, Req $in): Reply`.
`Req` and `Reply` must provide `mergeFromString()` and `serializeToString()`, as
protoc-generated message classes do. Other public methods are ignored. Only unary
methods are supported; server-streaming bodies are not carried.

> **Do not implement the generated service interface.** It uses
> `Spiral\RoadRunner\GRPC\ContextInterface` as the first parameter, which conflicts
> with the handler's `Volucer\Grpc\Context` parameter. The dispatcher matches handler
> methods by name; generated message classes can be used as-is.

Register services in the project-root `grpc-services.php`. Applications without
gRPC services can omit this file:

```php
<?php // grpc-services.php

use Volucer\Grpc\ServiceDispatcher;

return static function (ServiceDispatcher $rpc): void {
    $rpc->service('greeter.Greeter', \App\Grpc\GreeterService::class);
};
```

The service name is the `.proto` package and service name combined. Class-name
handlers are resolved through the `AppContext` container, like controllers.

Configure the backend to allow each service; otherwise Volucer rejects the call
before it reaches a worker:

```toml
[backends.app]
kind = "worker"
command = "php vendor/sailantis/azera-volucer/azera-worker.php"
grpc_services = ["greeter.Greeter"]     # or grpc_proto = ["proto/"] or grpc_serve_any = true
```

### Reporting errors

Throw `Volucer\Grpc\GrpcStatusException` to set the gRPC status:

```php
use Volucer\Grpc\GrpcStatusException;

throw GrpcStatusException::notFound('No user ' . $in->getId());
```

Other exceptions produce `INTERNAL` with a generic client message; details are
logged. Unknown services or methods produce `UNIMPLEMENTED`. A body that is not
one valid, uncompressed frame produces `INVALID_ARGUMENT`.

### The call context

`Volucer\Grpc\Context` provides call metadata (`metadata()` and `metadataValue()`),
peer address, cookies, security status, and the method as `[service, method]`.
`withValue()` returns a copy with a value added.

### Generating the message classes

Generate message classes with `protoc` and use the `google/protobuf` runtime or
`ext-protobuf`. Any PHP protobuf code generator is suitable:

```bash
protoc --php_out=generated proto/greeter.proto
```

The handler requires the generated message classes, not a service interface. The
RoadRunner protoc plugin's interface uses `ContextInterface` and cannot be
implemented by these handlers. If you also use the RoadRunner adapter, see
[azera-roadrunner's `bin/proto.php`](https://github.com/sailantis/azera-roadrunner)
for a script that generates both from one `.proto` file.

---

## Sessions

PHP's built-in session cookie handling cannot send headers from a worker: `header()`, `setcookie()`,
and `headers_list()` have no effect. The `Volucer\Session` component from
`sailantis/volucer-worker` provides the adapter integration:

- It reads the session ID from the request's `Cookie` header before the application runs, so
  `SessionMiddleware` can access it as under FPM.
- It adds a `Set-Cookie` header to the response when a session starts.

At the start of each request, it adjusts `session.use_cookies` and `session.cache_limiter` so PHP does
not attempt to send headers through the worker SAPI. A session ID supplied by the client is retained.

The session ID is cleared between requests because `session_id()` persists for the lifetime of the worker.
This prevents a request without a session cookie from inheriting the previous request's session.

The `session.name` and `session.cookie_*` settings are respected. Set a custom cookie name with
`session_name('_s')` in the worker customization file.

---

## Customising the worker

The application entry point does not need to change. For process-wide setup that needs the booted
container, add a project-root `volucer-worker.php` that returns a callable accepting `AppContext`:

```php
<?php

use Azera\AppContext;

return static function (AppContext $ctx): void {
    session_name('_s');
};
```

The callable runs once before the first request. Use it for process-wide settings such as
`session_name()`, which must be set before a session starts.

Register a custom 404 handler on the application context in its bootstrap. The FPM entry point and
workers then use the same `Azera\Core\NotFoundHandlerInterface` implementation:

```php
<?php
namespace App\Support;

use Azera\Core\NotFoundHandlerInterface;
use Azera\Http\Request;
use Azera\Http\Response;

final class NotFoundHandler implements NotFoundHandlerInterface
{
    public function for(Request $request): Response
    {
        return Response::html(
            "<h1>404 Not Found</h1><p>No route {$request->method()} {$request->path()}.</p>",
            404,
        );
    }
}
```

```php
$ctx->set(NotFoundHandlerInterface::class, new App\Support\NotFoundHandler());
```

This keeps 404 handling consistent across FPM, RoadRunner, and Volucer.

---

## Differences from `azera-roadrunner`

Both adapters use the same framework integration with different worker transports:

- **Request conversion.** RoadRunner provides PSR-7 requests, which its adapter converts to Azera.
  Volucer provides request data through its worker protocol, so this adapter does not require PSR-7
  conversion or `nyholm/psr7`.
- **Request bodies.** Azera's `Request::setRawBody()` lets the adapter supply the body directly.
- **Sessions.** Both adapters use `Volucer\Session` from the worker SDK to transfer the session ID
  from the request cookie and add `Set-Cookie` to the response.
- **`dd()` handling.** In dump-halt mode, `dd()` returns a 500 response containing the dump instead
  of exiting the worker.
- **gRPC integration.** RoadRunner's gRPC plugin parses protobuf messages and uses
  `Spiral\RoadRunner\GRPC\ContextInterface`. Volucer forwards framed messages and relays status
  trailers; this adapter handles framing and status mapping. Handlers use
  `(Volucer\Grpc\Context $ctx, Req $in): Reply` and do not require `spiral/roadrunner-grpc`.

---

## Project layout

```text
src/
├── WorkerBootstrap.php                 # boots the application's BootstrapProvider
├── Http/
│   ├── VolucerHttpWorker.php           # HTTP worker loop; registers the gRPC handler
│   └── Adapter/VolucerToAzeraRequest.php
└── Grpc/
    ├── VolucerGrpcWorker.php           # gRPC worker; resets request scope
    ├── GrpcDispatcher.php              # connects the SDK dispatcher to Azera services
    ├── Service.php                     # handler base class with common services
    └── ServiceRegistry.php             # loads the project-root grpc-services.php
                                        # protocol handling lives in Volucer\Grpc\*
                                        # in sailantis/volucer-worker

azera-worker.php                        # entry point for HTTP and gRPC
config/grpc-services.example.php        # example service registration
examples/src/Grpc/GreeterService.php    # example gRPC handler
```

---

## Testing

```bash
composer test
```

The suite runs without PHP-FPM, a socket, or the Volucer binary. It drives the worker over in-memory
streams containing protocol frames and tests request translation, response framing, and per-request
state reset. The gRPC tests also cover framing, status mapping, and the `grpc-status` header that Volucer
converts to a trailer.

---

## License

MIT — see [LICENSE](LICENSE).
