<?php

declare(strict_types=1);

namespace Hn\McpServer\Http;

use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Logging for the catch-all of endpoints that answer unauthenticated callers
 * with a generic server_error.
 */
trait ServerErrorLoggingTrait
{
    /**
     * Log a failure without letting the logging itself fail the response.
     *
     * TYPO3's log writers throw when they cannot write (FileWriter on an
     * unwritable var/log), and their messages name file paths. Such an
     * exception must not replace the generic answer, so the failure goes to
     * PHP's error log instead.
     *
     * The exception object itself is not passed on: its string form carries a
     * stack trace with call arguments, and those include credentials such as
     * the authorization code being redeemed. Only the class, message, origin
     * and an argument-free trace are logged.
     */
    private function logServerError(string $message, \Throwable $exception): void
    {
        $summary = $message . ': ' . get_class($exception) . ': ' . $exception->getMessage();
        try {
            GeneralUtility::makeInstance(LogManager::class)->getLogger(static::class)
                ->error($summary, [
                    'file' => $exception->getFile() . ':' . $exception->getLine(),
                    'trace' => $this->traceWithoutArguments($exception),
                ]);
        } catch (\Throwable $loggingFailure) {
            error_log($summary . ' (logging failed: ' . $loggingFailure->getMessage() . ')');
        }
    }

    /**
     * @return list<string> One "file:line class::function()" entry per frame
     */
    private function traceWithoutArguments(\Throwable $exception): array
    {
        $frames = [];
        foreach ($exception->getTrace() as $frame) {
            $frames[] = ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? 0) . ' '
                . ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '') . '()';
        }
        return $frames;
    }
}
