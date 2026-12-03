<?php

namespace App\Support;

/**
 * Append-only diagnostic log for the checkout/order flow, written straight to
 * storage/logs/order-flow.log so a single run can be read without the Laravel
 * log channel. Never throws: a logging failure must not break checkout.
 *
 * Contains customer values (phone, city text) on purpose for debugging; the file
 * is local-only and must not be shipped to shared log sinks.
 */
class OrderFlowLog
{
    public static function write(string $event, array $context = []): void
    {
        try {
            $line = json_encode([
                'at' => now()->toIso8601String(),
                'event' => $event,
            ] + $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

            $path = storage_path('logs/order-flow.log');
            $dir = dirname($path);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            file_put_contents($path, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Diagnostics only.
        }
    }
}
