<?php
declare(strict_types=1);

namespace App\Core;

/** Minimal file logger with daily rotation. Writes outside the web root. */
final class Logger
{
    private static ?string $dir = null;
    private static string $minLevel = 'debug';
    private static bool $inHandler = false;

    public static function configure(string $dir, string $minLevel = 'debug'): void
    {
        self::$dir = rtrim($dir, '/');
        self::$minLevel = strtolower($minLevel);
        if (!is_dir(self::$dir)) {
            @mkdir(self::$dir, 0775, true);
        }
    }

    public static function debug(string $msg, array $ctx = []): void
    {
        self::write('debug', $msg, $ctx);
    }

    public static function info(string $msg, array $ctx = []): void
    {
        self::write('info', $msg, $ctx);
    }

    public static function warning(string $msg, array $ctx = []): void
    {
        self::write('warning', $msg, $ctx);
    }

    public static function error(string $msg, array $ctx = []): void
    {
        self::write('error', $msg, $ctx);
    }

    /**
     * Send the warnings of PHP into the log of the application.
     *
     * The notices and the deprecations are left to the host, which writes them
     * in its own error log: they are noise. The warnings are kept here,
     * because they are the first sign of a broken request.
     *
     * The handler returns false, so PHP writes the warning in the log of the
     * host as well: nothing is hidden, the failure is simply recorded twice,
     * once in each place.
     */
    public static function installErrorHandler(): void
    {
        set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
            if (self::$inHandler) {
                return false;
            }
            // The @ of the caller hides the problem; do not record it.
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            if (!in_array($severity, [E_WARNING, E_USER_WARNING, E_RECOVERABLE_ERROR, E_USER_ERROR], true)) {
                return false;
            }
            self::$inHandler = true;
            try {
                self::warning('PHP raised a warning', [
                    'error' => $message,
                    'file' => $file . ':' . $line,
                ]);
            } finally {
                self::$inHandler = false;
            }
            return false;
        });
    }

    /**
     * The frames of a call, as a short list of "file:line".
     *
     * A log entry that names only the line where the exception was thrown is
     * rarely enough: the frame that called it is the one to look at.
     *
     * @return array<int,string>
     */
    public static function trace(\Throwable $error, int $frames = 5): array
    {
        $out = [];
        foreach ($error->getTrace() as $frame) {
            if (isset($frame['file']) && is_string($frame['file'])) {
                $out[] = $frame['file'] . ':' . (int) ($frame['line'] ?? 0);
            }
            if (count($out) >= $frames) {
                break;
            }
        }
        return $out;
    }

    /**
     * Delete the log files that are older than the given number of days.
     *
     * The log of the application is never pruned by itself, so a busy
     * installation fills the space of the host one file per day.
     */
    public static function prune(int $keepDays = 30): int
    {
        if (self::$dir === null || !is_dir(self::$dir)) {
            return 0;
        }
        $removed = 0;
        $cutoff = time() - ($keepDays * 86400);
        foreach (glob(self::$dir . '/app-*.log') ?: [] as $file) {
            $date = substr(basename($file), 4, 10);
            $stamp = strtotime($date . ' 00:00:00');
            if ($stamp === false || $stamp >= $cutoff) {
                continue;
            }
            if (@unlink($file)) {
                $removed++;
            }
        }
        return $removed;
    }

    private static function write(string $level, string $msg, array $ctx): void
    {
        $order = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];
        if (($order[$level] ?? 3) < ($order[self::$minLevel] ?? 0)) {
            return;
        }
        if (self::$dir === null) {
            self::$dir = rtrim(Config::str('STORAGE_PATH', sys_get_temp_dir()), '/') . '/logs';
            if (!is_dir(self::$dir)) {
                @mkdir(self::$dir, 0775, true);
            }
        }
        $line = sprintf(
            "[%s] %s: %s%s\n",
            date('Y-m-d H:i:s'),
            strtoupper($level),
            $msg,
            $ctx ? ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ''
        );
        @file_put_contents(self::$dir . '/app-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }
}
