<?php

/**
 * Delete sessions nobody can resume any more.
 *
 * Runs late in the daily event so it cannot use up the time of other handlers.
 * Prints one line for the container log and never throws.
 */

try {
    $cutoff = Session::getStaleCutoff();

    if ($cutoff === null) {
        echo "[prune-sessions] skipped: neither Session::\$timeout nor Session::\$cookieExpires is set\n";
        return;
    }

    $result = Session::pruneStale();

    printf(
        "[prune-sessions] deleted %u sessions idle since before %s%s\n",
        $result['deleted'],
        gmdate('Y-m-d\TH:i:s\Z', $cutoff),
        $result['complete'] ? '' : ' (time limit reached, the rest is left for the next run)'
    );
} catch (\Throwable $e) {
    printf("[prune-sessions] failed: %s: %s\n", $e::class, preg_replace('/\s+/', ' ', $e->getMessage()));
}
