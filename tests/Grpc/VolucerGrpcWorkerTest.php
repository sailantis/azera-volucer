<?php

declare(strict_types=1);

namespace Azera\Volucer\Tests\Grpc;

use Azera\AppContext;
use Azera\Volucer\Grpc\GrpcDispatcher;
use Azera\Volucer\Grpc\Service;
use Volucer\GrpcResponse;
use Azera\Volucer\Grpc\VolucerGrpcWorker;
use Azera\Volucer\Http\VolucerHttpWorker;
use Azera\Core\Dispatcher;
use Azera\Core\Router;
use Google\Protobuf\StringValue;
use PHPUnit\Framework\TestCase;
use Volucer\Frame;
use Volucer\Header;
use Volucer\MessageType;
use Volucer\Worker;

/**
 * A handler for the loop test: no `$seen` bookkeeping, just a reply.
 */
final class LoopingGreeter extends Service
{
    public function SayHello(\Volucer\Grpc\Context $ctx, StringValue $in): StringValue
    {
        return new StringValue(['value' => 'Hello ' . $in->getValue()]);
    }
}

/**
 * gRPC through the real worker loop.
 *
 * The dispatcher tests above drive `handle()` directly. This one matters for a
 * different reason: Volucer classifies a call by content type, moves `grpc-status`
 * and `grpc-message` into the *trailers*, and refuses a gRPC answer whose HTTP
 * status is not 200. All three are properties of the bytes on the wire, so they
 * are asserted against real frames rather than against an adapter method.
 */
final class VolucerGrpcWorkerTest extends TestCase
{
    /**
     * Frame one message the way a gRPC client would.
     */
    private static function framed(StringValue $message): string
    {
        $bytes = $message->serializeToString();

        return "\x00" . pack('N', strlen($bytes)) . $bytes;
    }

    /** @return resource */
    private static function sink()
    {
        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            throw new \RuntimeException('could not open an in-memory stream');
        }

        return $stream;
    }

    /**
     * Run the loop over one request frame and return the RESPONSE head plus its body.
     *
     * @param array<string, mixed> $metadata The REQUEST metadata to send.
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function serveRequest(array $metadata, string $body = '', ?VolucerGrpcWorker $grpc = null): array
    {
        $bytes = (new Frame(MessageType::HELLO, 0, json_encode(
            ['protocol_version' => Header::PROTOCOL_VERSION],
            JSON_THROW_ON_ERROR,
        ), Header::FLAG_LAST))->encode();

        $bytes .= (new Frame(MessageType::REQUEST, 1, json_encode(
            $metadata + ['body_len' => strlen($body)],
            JSON_THROW_ON_ERROR,
        ), Header::FLAG_LAST))->encode();

        if ($body !== '') {
            $bytes .= (new Frame(MessageType::BODY, 1, $body, Header::FLAG_LAST))->encode();
        }

        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            throw new \RuntimeException('could not open an in-memory stream');
        }

        fwrite($stream, $bytes);
        rewind($stream);

        $out = self::sink();

        (new VolucerHttpWorker(
            AppContext::instance(),
            new Router(),
            new Dispatcher(),
            grpc: $grpc ?? new VolucerGrpcWorker(
                AppContext::instance(),
                GrpcDispatcher::create(AppContext::instance())
                    ->service('greeter.Greeter', LoopingGreeter::class),
            ),
        ))->run(new Worker($stream, $out, self::sink()));

        rewind($out);
        $written = (string) stream_get_contents($out);

        // The handshake's HELLO_ACK is the first frame written, so the reply is
        // found by walking frames rather than by reading the stream's start.
        $offset = 0;
        $answer = ['status' => 0, 'headers' => [], 'body' => ''];

        while ($offset + Header::HEADER_LEN <= strlen($written)) {
            $header = Header::decode(substr($written, $offset, Header::HEADER_LEN));
            $offset += Header::HEADER_LEN;
            $payload = substr($written, $offset, $header->payloadLen);
            $offset += $header->payloadLen;

            if ($header->messageType === MessageType::RESPONSE) {
                /** @var array{status: int, headers: list<array{0: string, 1: string}>} $head */
                $head = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

                $answer['status'] = $head['status'];

                foreach ($head['headers'] as [$name, $value]) {
                    $answer['headers'][strtolower($name)] = $value;
                }
            } elseif ($header->messageType === MessageType::BODY) {
                $answer['body'] .= $payload;
            }
        }

        return $answer;
    }

    /**
     * The metadata a gRPC call arrives with.
     *
     * @return array<string, mixed>
     */
    private static function callMetadata(string $uri): array
    {
        return [
            'method' => 'POST',
            'uri' => $uri,
            'protocol' => 'HTTP/2',
            'headers' => [
                ['content-type', 'application/grpc+proto'],
                ['te', 'trailers'],
                ['x-tenant', 'acme'],
            ],
            'remote_addr' => '127.0.0.1',
            'script_filename' => '/srv/app/public/index.php',
            'https' => false,
        ];
    }

    public function testACallIsAnsweredWithAGrpcReply(): void
    {
        $answer = self::serveRequest(
            self::callMetadata('/greeter.Greeter/SayHello'),
            self::framed(new StringValue(['value' => 'ada'])),
        );

        // A gRPC reply is an HTTP 200 whatever the outcome; Volucer refuses a
        // worker that reports anything else.
        $this->assertSame(200, $answer['status']);
        $this->assertSame('0', $answer['headers']['grpc-status'] ?? null);
        $this->assertSame('application/grpc+proto', $answer['headers']['content-type'] ?? null);
        $this->assertArrayNotHasKey('grpc-message', $answer['headers'], 'a success has nothing to say');

        $reply = new StringValue();
        $reply->mergeFromString(substr($answer['body'], 5));

        $this->assertSame('Hello ada', $reply->getValue());
    }

    /**
     * The status and reason travel as ordinary response headers on the worker
     * protocol; Volucer is what moves them into trailers.
     */
    public function testAFailureStatesItsStatusAndReasonInTheHeaders(): void
    {
        $answer = self::serveRequest(self::callMetadata('/greeter.Greeter/Nope'));

        $this->assertSame(200, $answer['status'], 'even a failure is an HTTP 200');
        $this->assertSame((string) GrpcResponse::UNIMPLEMENTED, $answer['headers']['grpc-status'] ?? null);
        $this->assertStringContainsString('Nope', $answer['headers']['grpc-message'] ?? '');
        $this->assertSame('', $answer['body'], 'a failed call carries no message');
    }

    public function testAnHttpRequestStillReachesTheRouter(): void
    {
        // The same loop serves both protocols: a non-gRPC request is not
        // intercepted by the gRPC handler, and the empty router answers 404.
        $answer = self::serveRequest([
            'method' => 'GET',
            'uri' => '/nope',
            'protocol' => 'HTTP/1.1',
            'headers' => [['Host', 'example.test']],
            'remote_addr' => '127.0.0.1',
            'script_filename' => '/srv/app/public/index.php',
            'https' => false,
        ]);

        $this->assertSame(404, $answer['status']);
        $this->assertArrayNotHasKey('grpc-status', $answer['headers']);
    }
}
