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
     */
    private function logServerError(string $message, \Throwable $exception): void
    {
        try {
            GeneralUtility::makeInstance(LogManager::class)->getLogger(static::class)
                ->error($message . ': ' . $exception->getMessage(), ['exception' => $exception]);
        } catch (\Throwable $loggingFailure) {
            error_log($message . ': ' . $exception->getMessage()
                . ' (logging failed: ' . $loggingFailure->getMessage() . ')');
        }
    }
}
