<?php

declare(strict_types=1);

namespace Azera\Volucer\Tests\Grpc;

use Azera\AppContext;
use Azera\Volucer\Grpc\ServiceRegistry;
use PHPUnit\Framework\TestCase;

final class ServiceRegistryTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryRoots = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryRoots as $root) {
            @unlink($root . '/' . ServiceRegistry::FILE);
            @rmdir($root);
        }

        $this->temporaryRoots = [];
    }

    /**
     * A throwaway project root containing `grpc-services.php` with the given body.
     */
    private function projectRoot(string $registrationFile): string
    {
        $root = sys_get_temp_dir() . '/azera-volucer-grpc-' . bin2hex(random_bytes(6));

        if (!mkdir($root, 0777, true) && !is_dir($root)) {
            throw new \RuntimeException('could not create ' . $root);
        }

        file_put_contents($root . '/' . ServiceRegistry::FILE, $registrationFile);

        $this->temporaryRoots[] = $root;

        return $root;
    }

    /**
     * A project with no registration file is not an error: it has no gRPC
     * services, and every call is answered UNIMPLEMENTED.
     */
    public function testAProjectWithoutARegistrationFileGetsAnEmptyDispatcher(): void
    {
        $root = sys_get_temp_dir() . '/azera-volucer-grpc-empty-' . bin2hex(random_bytes(6));
        mkdir($root, 0777, true);
        $this->temporaryRoots[] = $root;

        $dispatcher = ServiceRegistry::load(AppContext::instance(), $root);

        $this->assertSame([], $dispatcher->services());
    }

    public function testTheFileRegistersServicesThroughTheCallableItReturns(): void
    {
        $root = $this->projectRoot(<<<'PHP'
            <?php

            use Volucer\Grpc\ServiceDispatcher;
            use Azera\Volucer\Tests\Grpc\LoopingGreeter;

            return static function (ServiceDispatcher $rpc): void {
                $rpc->service('greeter.Greeter', LoopingGreeter::class);
            };
            PHP);

        $dispatcher = ServiceRegistry::load(AppContext::instance(), $root);

        $this->assertSame(['greeter.Greeter'], $dispatcher->services());
    }

    public function testAFileThatDoesNotReturnACallableIsRejected(): void
    {
        $root = $this->projectRoot('<?php return 42;');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('grpc-services.php must return a callable.');

        ServiceRegistry::load(AppContext::instance(), $root);
    }
}
