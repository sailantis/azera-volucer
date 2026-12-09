# Changelog

All notable changes to `sailantis/azera-volucer` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.9.0] - 2026-12-09

### Changed

- **`ServiceRegistry` uses the SDK's registration loader.** It delegates loading of the
  project-root `grpc-services.php` to `Volucer\Grpc\ServiceRegistry`, allowing all four adapters
  to share the same implementation. The Azera adapter continues to configure its dispatcher with
  `AppContext` and the logger.
- Requires `sailantis/volucer-worker` `^0.7`, which provides `Volucer\Grpc\ServiceRegistry`.

## [0.8.0] - 2026-12-09

### Added

- **gRPC services.** The same Volucer worker handles HTTP and gRPC, distinguishing
  calls by `content-type`. Register services in the project-root `grpc-services.php`;
  handlers use public methods with the signature
  `(Volucer\Grpc\Context $ctx, Req $in): Reply`, where `Req` and `Reply` are
  protoc-generated message classes. The SDK handles framing, message parsing, and
  mapping exceptions to `grpc-status` and `grpc-message` trailers.
  `VolucerHttpWorker` accepts an optional fifth `VolucerGrpcWorker` argument, which
  `azera-worker.php` configures automatically from `grpc-services.php`.
- **`google/protobuf` is suggested, not required.** It is needed only for message
  classes used by gRPC handlers, so HTTP-only applications need no additional
  dependency. Handlers with unavailable message classes are not registered as RPC
  methods; services without valid methods are rejected with an error naming the
  missing package.

### Changed

- `VolucerHttpWorker::run()` registers the supplied gRPC handler before starting
  the loop.
- **The gRPC protocol layer now resides in `sailantis/volucer-worker`
  (`Volucer\Grpc\…`).** Its `ServiceDispatcher` handles registration, protobuf
  binding, framing, and status mapping. This package provides Azera integration:
  `GrpcDispatcher::create()` connects it to `AppContext` and the logger, `Service`
  is the handler base class, and `ServiceRegistry` loads `grpc-services.php`.
  Replace this package's removed `RpcDispatcher`, `Context`, `MessageFramer`,
  `ServiceMethod`, `Status`, and `GrpcStatusException` with their
  `Volucer\Grpc\…` equivalents. Requires `sailantis/volucer-worker` `^0.6`.

## [0.7.0] - 2026-12-02

### Changed

- **The worker delegates routing, 404 and error handling to `Azera\Core\Kernel`.**
  `dispatch()` no longer matches and dispatches inline, so a not-found response, a
  405 with `Allow`, and an exception answered as a 500 all behave exactly as they do
  under FPM or RoadRunner. The application's 404 page is registered once on
  `AppContext` via `Azera\Core\NotFoundHandlerInterface` instead of being threaded
  through the worker.
- **The `$notFoundHandler` constructor argument is now
  `NotFoundHandlerInterface|null`**, not `Closure|null`. It remains only as a test
  override; applications should register the handler on the context.
- **`volucer-worker.php` returns `void`.** Its callable runs once for per-process
  setup and no longer returns a not-found handler. An existing file that returns a
  closure still loads, but the closure is ignored — move the policy onto the context.

## [0.4.2] - 2026-11-16

First tagged release. Version numbers follow `sailantis/azera-framework`, and
`dev-main` is now aliased to `0.4.x-dev` to match.

### Added

- An HTTP worker that serves Azera requests from persistent volucer workers,
  reusing the framework's `AppContext` container, `Router`, `Dispatcher` and
  middleware pipeline.
