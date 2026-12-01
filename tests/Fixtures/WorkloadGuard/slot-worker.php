<?php

declare(strict_types=1);

require __DIR__ . '/../../../vendor/autoload.php';

use App\Api\WorkloadGuard;

$storageDir = $argv[1] ?? null;
$maxConcurrent = isset($argv[2]) ? (int) $argv[2] : 0;

if (!is_string($storageDir) || $storageDir === '' || $maxConcurrent < 1) {
    fwrite(STDERR, "Invalid workload guard worker arguments\n");
    exit(1);
}

try {
    $guard = new WorkloadGuard($storageDir, $maxConcurrent);

    if (!$guard->acquire()) {
        fwrite(STDOUT, "REJECTED\n");
        fflush(STDOUT);
        exit(0);
    }

    fwrite(STDOUT, "ACQUIRED\n");
    fflush(STDOUT);

    $command = fgets(STDIN);

    if ($command !== false && trim($command) === 'RELEASE') {
        $guard->release();
        fwrite(STDOUT, "RELEASED\n");
        fflush(STDOUT);
    }

    // stdin reached EOF without RELEASE. Exit now so the OS drops the lock,
    // just as it would for an unexpectedly terminated request worker.
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . "\n");
    fflush(STDERR);
    exit(1);
}
