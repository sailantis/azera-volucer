<?php

declare(strict_types=1);

namespace Azera\Volucer\Tests\Grpc;

use Azera\AppContext;
use Azera\Lifecycle\RequestScoped;
use Volucer\Grpc\Context;
use Volucer\Grpc\GrpcStatusException;
use Azera\Volucer\Grpc\GrpcDispatcher;
use Volucer\Grpc\ServiceDispatcher;
use Azera\Volucer\Grpc\Service;
use Azera\Volucer\Grpc\VolucerGrpcWorker;
use Google\Protobuf\StringValue;
use PHPUnit\Framework\TestCase;
use Volucer\GrpcResponse;
use Volucer\Request as VolucerRequest;

/**
 * A handler whose methods cover what a test needs to observe: a reply, a chosen
 * status, an uncaught failure, and a helper that is not an RPC method.
 */
final class EchoService extends Service
{
    /** The context the last call was given, so a test can inspect its metadata. */
    public ?Context $seen = null;

    public function SayHello(Context $ctx, StringValue $in): StringValue
    {
        $this->seen = $ctx;

        return new StringValue(['value' => 'Hello ' . $in->getValue()]);
    }

    public function Fail(Context $ctx, StringValue $in): StringValue
    {
        throw GrpcStatusException::notFound('no such user: ' . $in->getValue());
    }

    public function Boom(Context $ctx, StringValue $in): StringValue
    {
        throw new \RuntimeException('the handler exploded');
    }

    /**
     * Not an RPC method — one parameter, so registration ignores it.
     */
    public function helper(): StringValue
    {
        return new StringValue();
    }
}

final class GrpcDispatcherTest extends TestCase
{
    private EchoService $service;

    protected function setUp(): void
    {
        $this->service = new EchoService();
    }

    private function dispatcher(): ServiceDispatcher
    {
        return (GrpcDispatcher::create(AppContext::instance()))
            ->service('greeter.Greeter', $this->service);
    }

    private static function request(
        string $uri = '/greeter.Greeter/SayHello',
        string $body = '',
        array $headers = [],
    ): VolucerRequest {
        return new VolucerRequest(
            method: 'POST',
            uri: $uri,
            protocol: 'HTTP/2',
            headers: $headers + ['content-type' => 'application/grpc+proto', 'te' => 'trailers'],
            remoteAddr: '127.0.0.1',
            scriptFilename: '/srv/app/public/index.php',
            https: false,
            body: $body,
        );
    }

    /**
     * Frame one message the way a gRPC client would.
     */
    private static function framed(StringValue $message): string
    {
        $bytes = $message->serializeToString();

        return "\x00" . pack('N', strlen($bytes)) . $bytes;
    }

    /**
     * Unframe a reply, asserting it is one well-formed message.
     */
    private static function unframed(GrpcResponse $response): string
    {
        self::assertSame("\x00", $response->payload[0] ?? null, 'the reply is framed');

        /** @var array{1: int} $length */
        $length = unpack('N', substr($response->payload, 1, 4));

        self::assertSame($length[1], strlen($response->payload) - 5, 'the declared length is the message');

        return substr($response->payload, 5);
    }

    private static function replyOf(GrpcResponse $response): StringValue
    {
        $reply = new StringValue();
        $reply->mergeFromString(self::unframed($response));

        return $reply;
    }

    public function testACallIsDispatchedToTheServiceMethod(): void
    {
        $response = $this->dispatcher()->handle(
            self::request(body: self::framed(new StringValue(['value' => 'ada'])))
        );

        $this->assertTrue($response->isOk());
        $this->assertSame('Hello ada', self::replyOf($response)->getValue());
    }

    public function testAnUnregisteredServiceIsUnimplemented(): void
    {
        $response = $this->dispatcher()->handle(self::request('/other.Service/SayHello'));

        $this->assertSame(GrpcResponse::UNIMPLEMENTED, $response->status);
        $this->assertStringContainsString('greeter.Greeter', $response->reason);
    }

    public function testAnUnknownMethodIsUnimplemented(): void
    {
        $response = $this->dispatcher()->handle(self::request('/greeter.Greeter/Nope'));

        $this->assertSame(GrpcResponse::UNIMPLEMENTED, $response->status);
        $this->assertStringContainsString('SayHello', $response->reason);
    }

    public function testAPathThatIsNotAMethodPathIsInvalidArgument(): void
    {
        $response = $this->dispatcher()->handle(self::request('/not-a-method-path'));

        $this->assertSame(GrpcResponse::INVALID_ARGUMENT, $response->status);
    }

    /**
     * A thrown status exception is the handler choosing the code the client reads.
     */
    public function testAGrpcStatusExceptionBecomesThatStatus(): void
    {
        $response = $this->dispatcher()->handle(self::request(
            '/greeter.Greeter/Fail',
            self::framed(new StringValue(['value' => '42'])),
        ));

        $this->assertSame(GrpcResponse::NOT_FOUND, $response->status);
        $this->assertSame('no such user: 42', $response->reason);
        $this->assertSame('', $response->payload, 'a failed call carries no message');
    }

    public function testAnUncaughtExceptionBecomesInternalWithoutLeakingDetail(): void
    {
        $response = $this->dispatcher()->handle(self::request('/greeter.Greeter/Boom'));

        $this->assertSame(GrpcResponse::INTERNAL, $response->status);
        $this->assertStringNotContainsString('exploded', $response->reason);
    }

    public function testAnUnframedRequestBodyIsInvalidArgument(): void
    {
        $response = $this->dispatcher()->handle(self::request(body: 'not framed'));

        $this->assertSame(GrpcResponse::INVALID_ARGUMENT, $response->status);
    }

    public function testAFrameWhoseLengthDisagreesIsInvalidArgument(): void
    {
        $response = $this->dispatcher()->handle(self::request(body: "\x00" . pack('N', 99) . 'short'));

        $this->assertSame(GrpcResponse::INVALID_ARGUMENT, $response->status);
    }

    public function testACompressedRequestIsUnimplemented(): void
    {
        $response = $this->dispatcher()->handle(self::request(body: "\x01" . pack('N', 0)));

        $this->assertSame(GrpcResponse::UNIMPLEMENTED, $response->status);
    }

    /**
     * A method with no request fields is sent as a frame whose header declares an
     * empty message — a call that would otherwise be refused as unframed.
     */
    public function testAnEmptyMessageIsParsedAsTheDefault(): void
    {
        $response = $this->dispatcher()->handle(self::request(body: "\x00" . pack('N', 0)));

        $this->assertTrue($response->isOk());
        $this->assertSame('Hello ', self::replyOf($response)->getValue());
    }

    public function testMetadataCarriesClientHeadersButNotTheHttpEnvelope(): void
    {
        $this->dispatcher()->handle(self::request(headers: ['x-tenant' => 'acme']));

        $ctx = $this->service->seen;

        $this->assertNotNull($ctx);
        $this->assertSame('acme', $ctx->metadataValue('x-tenant'));
        $this->assertSame('acme', $ctx->metadataValue('X-Tenant'), 'metadata lookup is case-insensitive');
        $this->assertNull($ctx->metadataValue('content-type'));
        $this->assertNull($ctx->metadataValue('te'));
        $this->assertArrayNotHasKey('content-type', $ctx->metadata());
        $this->assertArrayHasKey('x-tenant', $ctx->metadata(), 'metadata names are lower-cased');
    }

    public function testTheContextKnowsTheMethodPeerAndScheme(): void
    {
        $this->dispatcher()->handle(self::request('/greeter.Greeter/SayHello'));

        $ctx = $this->service->seen;

        $this->assertNotNull($ctx);
        $this->assertSame(['greeter.Greeter', 'SayHello'], $ctx->method());
        $this->assertSame('127.0.0.1', $ctx->peerAddress());
        $this->assertFalse($ctx->isSecure());
    }

    /**
     * Values a wrapper stashes on the context are visible to the method it wraps,
     * and adding one leaves the original untouched.
     */
    public function testValuesCanBeCarriedOnTheContext(): void
    {
        $ctx = Context::fromRequest(self::request());
        $withUser = $ctx->withValue('user', 'ada');

        $this->assertNull($ctx->getValue('user'));
        $this->assertSame('ada', $withUser->getValue('user'));
        $this->assertSame(['user' => 'ada'], $withUser->getValues());
    }

    public function testAHandlerWithoutAnyRpcMethodIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (GrpcDispatcher::create(AppContext::instance()))->service('greeter.Greeter', new class () {
            public function helper(): string
            {
                return 'not an RPC';
            }
        });
    }

    /**
     * A method whose first parameter cannot receive the call's context is not an
     * RPC method, so a class that declares no other has nothing to register.
     */
    public function testAMethodWhoseFirstParameterIsNotAContextIsNotAnRpcMethod(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (GrpcDispatcher::create(AppContext::instance()))->service('greeter.Greeter', new class () {
            public function SayHello(\stdClass $ctx, StringValue $in): StringValue
            {
                return $in;
            }
        });
    }

    public function testARegisteredServiceReportsItsName(): void
    {
        $dispatcher = $this->dispatcher();

        $this->assertTrue($dispatcher->has('greeter.Greeter'));
        $this->assertFalse($dispatcher->has('other.Service'));
        $this->assertSame(['greeter.Greeter'], $dispatcher->services());
    }

    /**
     * The protobuf runtime is an optional dependency. An application with no gRPC
     * services must not need it, so nothing here may touch it — this test would
     * fatal if the adapter required it eagerly.
     */
    public function testAnApplicationWithNoGrpcServicesNeedsNoProtobufRuntime(): void
    {
        $dispatcher = GrpcDispatcher::create(AppContext::instance());

        $response = $dispatcher->handle(self::request());

        $this->assertSame(GrpcResponse::UNIMPLEMENTED, $response->status);
        $this->assertSame([], $dispatcher->services());
    }

    /**
     * A method whose message type cannot be loaded is not an RPC method, so a
     * project missing the optional runtime gets "nothing to register" rather than
     * an Error from reflection.
     */
    public function testAMethodNamingAnUnloadableMessageClassIsNotAnRpcMethod(): void
    {
        $handler = new class () {
            public function SayHello(Context $ctx, \This\Class\Was\Never\Installed $in): object
            {
                return $in;
            }

            public function SayHelloString(Context $ctx, string $in): string
            {
                return $in;
            }
        };

        $this->expectException(\InvalidArgumentException::class);

        (GrpcDispatcher::create(AppContext::instance()))->service('greeter.Greeter', $handler);
    }

    /**
     * The loop resets per-request Azera state after every call, failed or not.
     */
    public function testTheWorkerResetsRequestScopeAfterACall(): void
    {
        $counter = new class () implements RequestScoped {
            public int $resets = 0;

            public function resetState(): void
            {
                $this->resets++;
            }
        };

        AppContext::instance()->set('test.request-scoped', $counter);

        try {
            $worker = new VolucerGrpcWorker(AppContext::instance(), $this->dispatcher());

            $worker->answer(self::request());
            $worker->answer(self::request('/greeter.Greeter/Fail'));

            $this->assertSame(2, $counter->resets);
        } finally {
            AppContext::instance()->set('test.request-scoped', null);
        }
    }
}
