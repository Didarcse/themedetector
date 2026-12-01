<?php

declare(strict_types=1);

namespace App\Api;

use InvalidArgumentException;

/**
 * Host-global file-lock semaphore for expensive detection operations.
 *
 * WorkloadGuard bounds the number of detections that may be in flight at the
 * same time. It uses one exclusive advisory lock file per slot: a request
 * atomically takes the first free slot with a non-blocking flock and holds
 * that lock until the detection finishes. Because the operating system owns
 * the lock, a crashed worker releases its slot automatically and a live owner
 * can never have its slot reclaimed by a stale-TTL shortcut.
 *
 * Responsibilities:
 *
 * - Admit at most maxConcurrent detections across every guarded entry point.
 * - Deny acquisition immediately when no slot is free.
 * - Release the held slot exactly once on success, failure, or early return.
 * - Fail closed when the lock directory or any slot file is unusable.
 *
 * Design philosophy:
 *
 * - Atomic: every acquisition is a kernel-level flock, never a check-then-set
 *   counter update.
 * - Deadlock-free: only one slot is locked per request, and acquisition is
 *   non-blocking, so a request never waits for another request.
 * - Crash-safe: the OS releases locks when a process exits; no TTL is needed
 *   and no active owner can be mistaken for a stale one.
 * - Fail closed: if the storage directory or any slot file is unusable, or is
 *   detected as a symlink substitution, acquire() returns false instead of
 *   allowing unbounded concurrency.
 * - Path-checked: the lock directory is resolved and each slot path is checked
 *   before and after opening. PHP cannot make those checks atomic with fopen
 *   on every platform, so slot files must never be replaced while workers are
 *   active.
 * - Host-global: all PHP workers on the same host sharing this local
 *   filesystem directory share the cap. This is not cluster-global; multiple
 *   hosts each maintain their own independent set of slot files.
 * - Dependency-free: PHP core file I/O only.
 */
final class WorkloadGuard
{
    /** Safe fallback when configuration is missing or out of range. */
    public const DEFAULT_MAX_CONCURRENT = 10;

    /** Hard upper bound on slot files opened during one acquisition. */
    public const HARD_MAX_CONCURRENT = 64;

    private string $storageDir;
    private int $maxConcurrent;

    /** @var resource|null The exclusive handle for a successfully held slot. */
    private $activeHandle = null;

    /**
     * Create a workload guard.
     *
     * @param string $storageDir    Directory holding one lock file per slot.
     * @param int    $maxConcurrent Hard concurrency cap; must be 1..64.
     *
     * @throws InvalidArgumentException When the cap is outside the safe range.
     */
    public function __construct(string $storageDir, int $maxConcurrent)
    {
        if ($maxConcurrent < 1 || $maxConcurrent > self::HARD_MAX_CONCURRENT) {
            throw new InvalidArgumentException(
                'Max concurrent detections must be between 1 and ' . self::HARD_MAX_CONCURRENT . '.',
            );
        }

        $this->storageDir = rtrim($storageDir, '/\\');
        $this->maxConcurrent = $maxConcurrent;
    }

    /**
     * Return the configured concurrency cap.
     */
    public function maxConcurrent(): int
    {
        return $this->maxConcurrent;
    }

    /**
     * Try to acquire one detection slot without waiting.
     *
     * All slot files are opened first. If any of them is unusable, no slot is
     * taken and false is returned, so a partially readable semaphore cannot
     * silently raise the effective limit.
     *
     * @return bool True when this guard instance now holds exactly one slot.
     */
    public function acquire(): bool
    {
        if ($this->activeHandle !== null) {
            return false;
        }

        $storageDir = $this->resolveStorageDirectory();

        if ($storageDir === null) {
            return false;
        }

        /** @var list<resource> $handles */
        $handles = [];

        try {
            for ($slot = 1; $slot <= $this->maxConcurrent; $slot++) {
                $handle = $this->openSlot($storageDir, $slot);

                if ($handle === null) {
                    return false;
                }

                $handles[] = $handle;
            }

            foreach ($handles as $handle) {
                if (@flock($handle, LOCK_EX | LOCK_NB)) {
                    $this->activeHandle = $handle;

                    return true;
                }
            }

            return false;
        } finally {
            foreach ($handles as $handle) {
                if ($handle !== $this->activeHandle && is_resource($handle)) {
                    fclose($handle);
                }
            }
        }
    }

    /**
     * Release the slot held by this guard instance, if any.
     *
     * Safe to call more than once. It only unlocks the handle this instance
     * acquired, so a duplicate or failed release cannot free another
     * request's slot.
     */
    public function release(): void
    {
        $handle = $this->activeHandle;

        if ($handle === null) {
            return;
        }

        $this->activeHandle = null;

        if (!is_resource($handle)) {
            return;
        }

        @flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Resolve and validate the directory that holds the slot files.
     *
     * A symlinked directory is rejected. Otherwise the resolved path is used
     * so every worker configured with the same absolute path converges on the
     * same directory even when an intermediate component is a symlink.
     */
    private function resolveStorageDirectory(): ?string
    {
        $directory = $this->storageDir;

        if ($directory === '') {
            return null;
        }

        @clearstatcache(true, $directory);

        if (is_link($directory)) {
            return null;
        }

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return null;
        }

        @clearstatcache(true, $directory);

        if (is_link($directory)) {
            return null;
        }

        $resolved = realpath($directory);

        if ($resolved === false || !is_dir($resolved)) {
            return null;
        }

        @clearstatcache(true, $resolved);

        return is_link($resolved) ? null : rtrim($resolved, '/\\');
    }

    /**
     * Open the lock file for one slot.
     *
     * The file is opened in c mode so it is created when missing and never
     * truncated. Symlinked or non-regular slot paths are rejected. A post-open
     * canonical/inode check narrows (but cannot portably eliminate) the window
     * between validation and opening.
     *
     * @return resource|null The open handle, or null when storage is unusable.
     */
    private function openSlot(string $storageDir, int $slot)
    {
        $path = $storageDir . DIRECTORY_SEPARATOR . sprintf('slot-%03d.lock', $slot);

        @clearstatcache(true, $path);

        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            return null;
        }

        $handle = @fopen($path, 'c');

        if ($handle === false) {
            return null;
        }

        @clearstatcache(true, $path);
        $canonical = realpath($path);

        if (
            is_link($path)
            || !is_file($path)
            || $canonical === false
            || !$this->pathsMatch($path, $canonical)
            || !$this->handleMatchesPath($handle, $path)
        ) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * Compare two paths using the target platform's path semantics.
     */
    private function pathsMatch(string $expected, string $actual): bool
    {
        $normalise = static function (string $path): string {
            return rtrim(str_replace('\\', '/', $path), '/');
        };

        $expectedPath = $normalise($expected);
        $actualPath = $normalise($actual);

        if (DIRECTORY_SEPARATOR === '\\') {
            return strcasecmp($expectedPath, $actualPath) === 0;
        }

        return $expectedPath === $actualPath;
    }

    /**
     * Confirm that the opened handle still refers to the validated path.
     *
     * Device/inode metadata is authoritative where the platform exposes it.
     * Some platforms report no inode, so the canonical-path and symlink checks
     * remain the portable fallback on those systems.
     *
     * @param resource $handle
     */
    private function handleMatchesPath($handle, string $path): bool
    {
        $opened = @fstat($handle);
        $onDisk = @lstat($path);

        if (!is_array($opened) || !is_array($onDisk)) {
            return false;
        }

        $openedDevice = (int) $opened['dev'];
        $onDiskDevice = (int) $onDisk['dev'];
        $openedInode = (int) $opened['ino'];
        $onDiskInode = (int) $onDisk['ino'];

        if ($openedDevice !== $onDiskDevice) {
            return false;
        }

        if ($openedInode === 0 || $onDiskInode === 0) {
            return true;
        }

        return $openedInode === $onDiskInode;
    }
}
