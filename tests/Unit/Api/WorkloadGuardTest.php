<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Api\WorkloadGuard;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Unit tests for the host-global file-lock concurrency guard.
 *
 * Verifies single-slot ownership, the hard concurrency cap, failed-acquisition
 * cleanup, crash/stale-owner behaviour, configuration validation, and the
 * fail-closed path when guard storage is unusable.
 *
 * Design philosophy:
 *
 * - Behaviour-driven: tests validate observable acquisition and release
 *   outcomes only.
 * - Deterministic: every guard instance represents one simulated request; no
 *   timing, sleeping, forking, or network access is involved.
 * - Uses a disposable storage directory per test.
 */
final class WorkloadGuardTest extends TestCase
{
    private string $storageDir;

    protected function setUp(): void
    {
        $this->storageDir = sys_get_temp_dir() . '/workload-guard-' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        $this->removePath($this->storageDir);
    }

    public function test_first_request_acquires_the_first_slot(): void
    {
        $guard = $this->guard(1);

        self::assertTrue($guard->acquire());
        self::assertFileExists($this->storageDir . '/slot-001.lock');

        $guard->release();
    }

    public function test_one_guard_instance_owns_at_most_one_slot_until_released(): void
    {
        $guard = $this->guard(2);

        self::assertTrue($guard->acquire());
        self::assertFalse($guard->acquire());

        $guard->release();

        self::assertTrue($guard->acquire());
        $guard->release();
    }

    public function test_requests_up_to_the_configured_limit_acquire_and_the_next_is_rejected(): void
    {
        $guards = [
            $this->guard(2),
            $this->guard(2),
        ];

        self::assertTrue($guards[0]->acquire());
        self::assertTrue($guards[1]->acquire());

        $rejected = $this->guard(2);
        self::assertFalse($rejected->acquire());

        $guards[0]->release();
        self::assertTrue($rejected->acquire());

        foreach ($guards as $guard) {
            $guard->release();
        }

        $rejected->release();
    }

    public function test_concurrent_acquisition_attempts_cannot_exceed_the_hard_limit(): void
    {
        $limit = WorkloadGuard::HARD_MAX_CONCURRENT;
        $guards = [];

        for ($i = 0; $i < $limit; $i++) {
            $guards[] = $this->guard($limit);
        }

        foreach ($guards as $index => $guard) {
            self::assertTrue($guard->acquire(), 'Guard ' . $index . ' should acquire a slot.');
        }

        $overflow = $this->guard($limit);
        self::assertFalse($overflow->acquire());

        foreach ($guards as $guard) {
            $guard->release();
        }

        self::assertTrue($overflow->acquire());
        $overflow->release();
    }

    public function test_release_is_idempotent_and_only_releases_the_owned_slot(): void
    {
        $owner = $this->guard(1);
        $other = $this->guard(1);

        self::assertTrue($owner->acquire());
        self::assertFalse($other->acquire());

        $owner->release();
        $owner->release();

        self::assertTrue($other->acquire());
        $other->release();
    }

    public function test_slot_is_released_when_work_throws(): void
    {
        $first = $this->guard(1);
        $second = $this->guard(1);

        self::assertTrue($first->acquire());

        try {
            throw new RuntimeException('simulated detection failure');
        } catch (RuntimeException) {
            // Expected: the caller observes the failure, while the guard is
            // still released below.
        } finally {
            $first->release();
        }

        self::assertTrue($second->acquire());
        $second->release();
    }

    public function test_failed_acquisition_does_not_corrupt_active_slots(): void
    {
        mkdir($this->storageDir, 0755, true);

        $active = $this->guard(1);
        self::assertTrue($active->acquire());

        // Make slot 2 unusable so acquisition must fail after inspecting
        // slot 1. The failed attempt must not unlock slot 1 or leak handles.
        mkdir($this->storageDir . '/slot-002.lock');

        $failing = $this->guard(2);
        self::assertFalse($failing->acquire());

        self::assertFalse($this->guard(1)->acquire());

        rmdir($this->storageDir . '/slot-002.lock');

        $replacement = $this->guard(2);
        self::assertTrue($replacement->acquire());

        $active->release();
        $replacement->release();
    }

    public function test_symlinked_slot_file_fails_closed(): void
    {
        mkdir($this->storageDir, 0755, true);

        $target = $this->storageDir . '/real-target.lock';
        file_put_contents($target, 'real lock target');

        $slot = $this->storageDir . '/slot-001.lock';
        if (@symlink($target, $slot) === false) {
            self::markTestSkipped('Creating file symlinks is not permitted in this environment.');
        }

        self::assertTrue(is_link($slot));
        self::assertFalse($this->guard(1)->acquire());
    }

    public function test_symlinked_lock_directory_fails_closed(): void
    {
        $target = $this->storageDir . '-target';
        $link = $this->storageDir . '-link';
        mkdir($target, 0755, true);

        try {
            if (@symlink($target, $link) === false) {
                self::markTestSkipped('Creating directory symlinks is not permitted in this environment.');
            }

            self::assertTrue(is_link($link));
            self::assertFalse((new WorkloadGuard($link, 1))->acquire());
        } finally {
            if (is_link($link)) {
                @unlink($link);
            }

            $this->removePath($target);
        }
    }

    public function test_stale_file_content_cannot_steal_a_live_owners_slot(): void
    {
        mkdir($this->storageDir, 0755, true);

        // Simulate stale metadata left by an old implementation. It has no
        // bearing on the kernel-held advisory lock.
        file_put_contents($this->storageDir . '/slot-001.lock', 'dead-owner');
        self::assertFileExists($this->storageDir . '/slot-001.lock');

        $guard = $this->guard(1);
        $other = $this->guard(1);

        self::assertTrue($guard->acquire());
        self::assertFalse($other->acquire());

        $guard->release();

        self::assertTrue($other->acquire());
        $other->release();
    }

    public function test_lock_is_recovered_when_an_owner_disappears_without_release(): void
    {
        mkdir($this->storageDir, 0755, true);

        $handle = fopen($this->storageDir . '/slot-001.lock', 'c');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        $guard = $this->guard(1);
        self::assertFalse($guard->acquire());

        // Closing the handle simulates process death: the OS releases the lock
        // immediately, with no TTL wait and no chance of reclaiming a live slot.
        fclose($handle);

        self::assertTrue($guard->acquire());
        $guard->release();
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidLimitProvider(): array
    {
        return [
            'zero cannot disable the guard' => [0],
            'negative' => [-1],
            'above hard limit' => [WorkloadGuard::HARD_MAX_CONCURRENT + 1],
        ];
    }

    #[DataProvider('invalidLimitProvider')]
    public function test_out_of_range_limits_are_rejected(int $maxConcurrent): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('between 1 and ' . WorkloadGuard::HARD_MAX_CONCURRENT);

        $this->guard($maxConcurrent);
    }

    public function test_fails_closed_when_the_storage_directory_cannot_be_created(): void
    {
        file_put_contents($this->storageDir, 'not-a-directory');

        $guard = $this->guard(2);

        self::assertFalse($guard->acquire());

        $guard->release();
    }

    public function test_max_concurrent_reports_the_configured_cap(): void
    {
        self::assertSame(7, $this->guard(7)->maxConcurrent());
    }

    private function guard(int $maxConcurrent): WorkloadGuard
    {
        return new WorkloadGuard($this->storageDir, $maxConcurrent);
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
