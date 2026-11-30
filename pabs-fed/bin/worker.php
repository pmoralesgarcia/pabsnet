<?php
// The background worker: verifies and acts on what the inbox queued, and delivers what this
// account sends. Runs in its own container (pabs-fed-worker) with the same image and data volume.
// It exits after an hour so Docker restarts it fresh; `--once` does a single pass, for testing.

require __DIR__ . '/../src/bootstrap.php';

use Fed\{Store, Worker};

$once = in_array('--once', $argv, true);
$stopAt = time() + 3600;
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$stop) { $stop = true; });
}
$store = Store::open();
fwrite(STDOUT, '[' . date('c') . "] pabs-fed worker started\n");
do {
    try {
        $done = Worker::tick($store);
    } catch (\Throwable $e) {
        // One bad row must not stop the worker. The message names the problem, never a key.
        fwrite(STDERR, '[' . date('c') . '] ' . get_class($e) . ': ' . $e->getMessage() . "\n");
        $done = 0;
    }
    if ($done > 0) {
        fwrite(STDOUT, '[' . date('c') . "] worked on $done\n");
    } elseif (!$once) {
        sleep(3);
    }
} while (!$once && !$stop && time() < $stopAt);
