<?php

declare(strict_types=1);

namespace GoSuccess\Bunny\Tests\Support;

use RuntimeException;

/**
 * Starts tests/Support/dropping-server.php: an HTTP/1.1 server that answers the
 * first request of a connection and drops the connection after receiving the next.
 */
final class DroppingServer
{
    /** @var resource|null */
    private mixed $process = null;

    /** @var non-empty-string */
    public readonly string $baseUri;

    public function __construct()
    {
        $process = proc_open(
            [\PHP_BINARY, __DIR__ . '/dropping-server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('Unable to start the dropping test server.');
        }

        $this->process = $process;
        $address = trim((string) fgets($pipes[1]));

        if ($address === '') {
            throw new RuntimeException('The dropping test server did not start.');
        }

        $this->baseUri = "http://{$address}";
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
