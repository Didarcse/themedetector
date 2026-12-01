<?php

declare(strict_types=1);

namespace Tests\Integration\Detection;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;

/**
 * Cross-process coverage for the file-lock workload guard.
 *
 * Each child worker is a separate PHP process that constructs the real
 * WorkloadGuard. Parent and child synchronise only through blocking pipes:
 * the parent reads a status line after acquisition and writes RELEASE when the
 * holder should give its slot back. No sleeping, polling loops, or port
 * allocation are involved.
 *
 * Design philosophy:
 *
 * - Real OS locks: two independent processes contend for the same slot files.
 * - Deterministic handoffs: pipe reads block until the child reaches a known
 *   state, then the parent drives the next step.
 * - Clean failure: children are force-terminated and reaped on every exit path.
 * - Bounded reads: stream timeouts are applied to stdout/stderr and a timed-out
 *   read fails the test after cleanup. PHP does not enforce stream timeouts on
 *   proc_open pipes on every platform (notably some Windows builds), so this
 *   bound is best-effort there rather than a universal guarantee.
 * - Bounded cleanup: proc_terminate() is called before proc_close() so a
 *   cooperative child cannot leave the parent waiting indefinitely. PHP has no
 *   proc_close() timeout; kernel-level uninterruptible waits remain outside
 *   this test's control.
 */
final class WorkloadGuardProcessTest extends TestCase
{
    private const WORKER = __DIR__ . '/../../Fixtures/WorkloadGuard/slot-worker.php';

    private string $storageDir;

    /** @var list<WorkloadGuardChildProcess> */
    private array $children = [];

    protected function setUp(): void
    {
        $this->storageDir = sys_get_temp_dir() . '/workload-guard-process-' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            $child->close();
        }

        $this->children = [];
        $this->removePath($this->storageDir);
    }

    public function test_one_slot_is_exclusive_across_processes_and_release_allows_reacquisition(): void
    {
        $holder = $this->startChild();
        self::assertSame('ACQUIRED', $holder->readStatus());

        $contender = $this->startChild();
        self::assertSame('REJECTED', $contender->readStatus());

        $holder->release();

        $reacquirer = $this->startChild();
        self::assertSame('ACQUIRED', $reacquirer->readStatus());
        $reacquirer->release();
    }

    public function test_slot_is_released_when_holding_child_is_terminated(): void
    {
        $holder = $this->startChild();
        self::assertSame('ACQUIRED', $holder->readStatus());

        $holder->terminate();

        $replacement = $this->startChild();
        self::assertSame('ACQUIRED', $replacement->readStatus());
        $replacement->release();
    }

    private function startChild(): WorkloadGuardChildProcess
    {
        $child = WorkloadGuardChildProcess::start(self::WORKER, $this->storageDir, 1);
        $this->children[] = $child;

        return $child;
    }

    private function removePath(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $item */
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($path);
    }
}

/**
 * A child PHP process under pipe-based test control.
 */
final class WorkloadGuardChildProcess
{
    private const READ_TIMEOUT_SECONDS = 5;

    /** @var resource */
    private $process;

    /** @var array{0: resource, 1: resource, 2: resource} */
    private array $pipes;

    private bool $closed = false;

    /**
     * @param resource                                  $process
     * @param array{0: resource, 1: resource, 2: resource} $pipes
     */
    private function __construct($process, array $pipes)
    {
        $this->process = $process;
        $this->pipes = $pipes;
    }

    public static function start(string $worker, string $storageDir, int $maxConcurrent): self
    {
        $command = sprintf(
            '%s %s %s %d',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($worker),
            escapeshellarg($storageDir),
            $maxConcurrent,
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $process = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);

        if (!is_resource($process)) {
            self::closePipes($pipes);
            Assert::fail('Could not start the workload guard child process.');
        }

        $stdin = $pipes[0] ?? null;
        $stdout = $pipes[1] ?? null;
        $stderr = $pipes[2] ?? null;

        if (!is_resource($stdin) || !is_resource($stdout) || !is_resource($stderr)) {
            self::terminateAndReap($process, $pipes);
            Assert::fail('The workload guard child process did not provide all three pipes.');
        }

        // Best effort: PHP does not enforce timeouts on proc_open pipes on
        // every platform. The timeout metadata is still checked below where
        // it is available.
        stream_set_timeout($stdin, self::READ_TIMEOUT_SECONDS);
        stream_set_timeout($stdout, self::READ_TIMEOUT_SECONDS);
        stream_set_timeout($stderr, self::READ_TIMEOUT_SECONDS);

        return new self($process, [0 => $stdin, 1 => $stdout, 2 => $stderr]);
    }

    public function readStatus(): string
    {
        $status = $this->readLine('reporting an acquisition status');

        if ($status !== 'ACQUIRED' && $status !== 'REJECTED') {
            $this->terminate();
            Assert::fail("Unexpected workload guard child status: {$status}");
        }

        return $status;
    }

    public function release(): void
    {
        $payload = "RELEASE\n";
        $written = fwrite($this->pipes[0], $payload);

        if ($written !== strlen($payload)) {
            $this->terminate();
            Assert::fail('Could not send RELEASE to the workload guard child process.');
        }

        fflush($this->pipes[0]);

        Assert::assertSame(
            'RELEASED',
            $this->readLine('confirming release'),
            'The workload guard child did not confirm a clean release.',
        );
    }

    public function terminate(): void
    {
        if ($this->closed) {
            return;
        }

        $status = proc_get_status($this->process);

        if ($status['running']) {
            self::forceTerminate($this->process);
        }

        $this->close();
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        self::terminateAndReap($this->process, $this->pipes);
    }

    private function readLine(string $context): string
    {
        $line = fgets($this->pipes[1]);

        if ($line === false) {
            $metadata = stream_get_meta_data($this->pipes[1]);

            if ($metadata['timed_out'] === true) {
                $this->terminate();
                Assert::fail("Timed out waiting for workload guard child {$context}.");
            }

            $error = $this->readStderr($context);
            $detail = $error === '' ? '' : ' stderr: ' . $error;

            Assert::fail("Workload guard child exited before {$context}.{$detail}");
        }

        return trim($line);
    }

    private function readStderr(string $context): string
    {
        $error = stream_get_contents($this->pipes[2]);
        $metadata = stream_get_meta_data($this->pipes[2]);

        if ($metadata['timed_out'] === true) {
            $this->terminate();
            Assert::fail("Timed out reading workload guard child stderr while {$context}.");
        }

        return $error === false ? '' : $error;
    }

    /**
     * @param array<int, mixed> $pipes
     */
    private static function closePipes(array $pipes): void
    {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
    }

    /**
     * @param resource          $process
     * @param array<int, mixed> $pipes
     */
    private static function terminateAndReap($process, array $pipes): void
    {
        self::closePipes($pipes);

        $status = proc_get_status($process);

        if ($status['running']) {
            self::forceTerminate($process);
        }

        proc_close($process);
    }

    /**
     * Windows proc_terminate() is already forceful; Unix uses SIGKILL so a
     * stuck child cannot keep proc_close() waiting.
     *
     * @param resource $process
     */
    private static function forceTerminate($process): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            proc_terminate($process);

            return;
        }

        proc_terminate($process, 9);
    }
}
