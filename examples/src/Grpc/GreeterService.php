<?php

namespace App\Grpc;

use Volucer\Grpc\Context;
use Azera\Volucer\Grpc\Service;
use GRPC\Greeter\HelloReply;
use GRPC\Greeter\HelloRequest;

/**
 * Example gRPC service handler.
 *
 * Extends Azera's {@see Service} base for convenient access to the context
 * (db, cache, logger, events). The method signature is what the dispatcher looks
 * for:
 *
 *   public function <RpcName>(Context $ctx, <Request> $in): <Response>
 *
 * Both message types are protoc-generated classes extending
 * `Google\Protobuf\Internal\Message`. The adapter unframes the request, parses
 * it, and frames the reply, so a handler only ever sees message objects.
 *
 * There is deliberately no `implements GreeterInterface` here, unlike the
 * RoadRunner example. The interface a protoc plugin generates for RoadRunner
 * declares `Spiral\RoadRunner\GRPC\ContextInterface` as the first parameter, and
 * PHP requires an implementing method to accept that exact type — which a
 * Volucer handler, handed Azera's own context, cannot. So this dispatcher matches
 * on the method name a call path names, not on an interface. `$package.$service`
 * from the `.proto` is the name to register; see `grpc-services.php`.
 *
 * Throw {@see \Volucer\Grpc\GrpcStatusException} to choose the
 * status code the client reads; any other exception becomes `INTERNAL`.
 */
class GreeterService extends Service
{
    public function SayHello(Context $ctx, HelloRequest $in): HelloReply
    {
        // Handlers have access to the persistent Azera services:
        // $this->db(), $this->cache(), $this->logger(), $this->events().

        return new HelloReply([
            'message' => 'Hello ' . $in->getName() . '!',
        ]);
    }
}
