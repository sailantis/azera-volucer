<?php

declare(strict_types=1);

namespace Azera\Volucer\Grpc;

use Azera\AppContext;
use Volucer\GrpcResponse;
use Volucer\Grpc\ServiceDispatcher;
use Volucer\Request as VolucerRequest;
use Volucer\Worker;

/**
 * Persistent gRPC worker loop for Volucer, Azera-flavoured.
 *
 * Volucer serves both protocols from one process: a call is identified by its
 * content type, so registering a handler here is all it takes for a worker that
 * already serves HTTP to answer gRPC too. The SDK owns the wire protocol and the
 * dispatch; this class adds the two things only an Azera application needs:
 *
 *  - the container reset after every call, because the container outlives the call
 *    and per-request services must not leak into the next one;
 *  - a last-resort net that keeps one broken call from taking the worker down.
 */
final class VolucerGrpcWorker
{
    public function __construct(
        private readonly AppContext $context,
        private readonly ServiceDispatcher $dispatcher,
    ) {
    }

    /**
     * Register the gRPC handler on a worker.
     *
     * Separate from {@see run()} so a worker can serve both halves: the HTTP loop
     * owns `run()`, and this only says who answers a call.
     */
    public function register(Worker $worker): void
    {
        $worker->onGrpc($this->handler($worker));
    }

    /**
     * Serve gRPC calls *only*, with no HTTP routes.
     *
     * For a process that exists to answer calls. A worker that serves both should
     * call {@see register()} and then run its HTTP loop instead.
     */
    public function run(?Worker $worker = null): void
    {
        $worker ??= Worker::create();

        $this->register($worker);

        $worker->run(static fn (): \Volucer\Response => \Volucer\Response::text(
            "this worker serves gRPC calls; an HTTP request reached it because its backend has no\n"
            . "HTTP route and this process has no HTTP handler\n",
            404,
        ));
    }

    /**
     * Answer one call.
     *
     * The reset happens in `finally` so a call that failed with a status code
     * still leaves nothing behind for the next one.
     */
    public function answer(VolucerRequest $request): GrpcResponse
    {
        try {
            return $this->dispatcher->handle($request);
        } finally {
            $this->context->clearRequestScope();
        }
    }

    /**
     * The closure the SDK calls.
     *
     * @return \Closure(VolucerRequest, Worker): GrpcResponse
     */
    private function handler(Worker $worker): \Closure
    {
        return function (VolucerRequest $request) use ($worker): GrpcResponse {
            try {
                return $this->answer($request);
            } catch (\Throwable $error) {
                // The dispatcher turns application failures into statuses; reaching
                // here means the adapter itself failed, and one broken call must not
                // cost the worker every call queued behind it.
                $worker->emitLog('unhandled gRPC error: ' . $error->getMessage(), 'error');

                return GrpcResponse::fail(GrpcResponse::INTERNAL, 'the application server failed to answer this call');
            }
        };
    }
}
