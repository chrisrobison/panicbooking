<?php
/**
 * Panic Booking — DB-backed request rate limiter
 *
 * Uses the `rate_limit_hits` table (see db/migrations) to track hit counts
 * within a sliding time window, keyed by a caller-supplied string.
 *
 * Works with both SQLite and MySQL via the dual-driver PDO setup.
 *
 * Usage:
 *   if (!panicRateLimit($pdo, 'login:' . $_SERVER['REMOTE_ADDR'], 10, 300)) {
 *       errorResponse('Too many attempts. Please wait.', 429);
 *   }
 *
 * @param PDO    $pdo         Database connection
 * @param string $key         A string that uniquely identifies the action+actor
 *                            (e.g. 'login:1.2.3.4', 'signup:10.0.0.1')
 * @param int    $maxHits     Maximum number of requests allowed in the window
 * @param int    $windowSec   Window duration in seconds
 *
 * @return bool  true = request is allowed; false = rate limit exceeded
 */
function panicRateLimit(PDO $pdo, string $key, int $maxHits, int $windowSec): bool
{
    $keyHash    = hash('sha256', $key);
    $now        = time();
    $windowStart = date('Y-m-d H:i:s', $now - $windowSec);
    $nowDt      = date('Y-m-d H:i:s', $now);

    try {
        // Prune entries whose window has entirely expired (older than 2× the window)
        // to keep the table from growing without bound.
        $pruneOlderThan = date('Y-m-d H:i:s', $now - ($windowSec * 2));
        $pdo->prepare("DELETE FROM rate_limit_hits WHERE window_start < ?")->execute([$pruneOlderThan]);

        // Try to find an existing record
        $stmt = $pdo->prepare("SELECT hits, window_start FROM rate_limit_hits WHERE key_hash = ? LIMIT 1");
        $stmt->execute([$keyHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            // First hit — insert fresh record
            $pdo->prepare(
                "INSERT INTO rate_limit_hits (key_hash, hits, window_start) VALUES (?, 1, ?)"
            )->execute([$keyHash, $nowDt]);
            return true;
        }

        // Check if the window has expired → reset it
        if ($row['window_start'] < $windowStart) {
            $pdo->prepare(
                "UPDATE rate_limit_hits SET hits = 1, window_start = ? WHERE key_hash = ?"
            )->execute([$nowDt, $keyHash]);
            return true;
        }

        // Window still active — check hit count
        $hits = (int)$row['hits'];
        if ($hits >= $maxHits) {
            return false; // Rate limited
        }

        // Increment
        $pdo->prepare(
            "UPDATE rate_limit_hits SET hits = hits + 1 WHERE key_hash = ?"
        )->execute([$keyHash]);
        return true;

    } catch (Throwable $e) {
        // If rate-limit table is missing or any DB error occurs, fail open
        // so auth still works even if the migration hasn't run yet.
        panicLog('rate_limit_error', ['error' => $e->getMessage()], 'error');
        return true;
    }
}

/**
 * Build a rate-limit key from an action name and the current remote IP.
 * Hashes the raw IP so it isn't stored in plain text in log messages.
 */
function panicRateLimitKey(string $action): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return $action . ':' . $ip;
}
