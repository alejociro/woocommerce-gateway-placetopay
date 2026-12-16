<?php

namespace PlacetoPay\PaymentMethod\Admin;

use PlacetoPay\PaymentMethod\CountryConfig;
use PlacetoPay\PaymentMethod\Logger\SensitiveData;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Reads the log files that WooCommerce writes for the gateway (source `CountryConfig::CLIENT_ID`), so the
 * merchant sees only the logs of this white label.
 *
 * Only the file handler of WooCommerce writes files, with the name `{source}-{date}-{hash}.log` in `WC_LOG_DIR`.
 * When the store logs to the database there are no files and the page links to the logs of WooCommerce.
 */
class LogReader
{
    /**
     * Bytes read from the end of a file, the newest entries.
     */
    const MAX_BYTES = 1048576;

    const LINE_PATTERN = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[^ ]*) ([A-Z]+) (.*)$/';

    const LEVELS = ['EMERGENCY', 'ALERT', 'CRITICAL', 'ERROR', 'WARNING', 'NOTICE', 'INFO', 'DEBUG'];

    public static function source(): string
    {
        return CountryConfig::CLIENT_ID;
    }

    /**
     * @return array[] Newest first: name, date and size of each file.
     */
    public function files(): array
    {
        if (!defined('WC_LOG_DIR') || !is_dir(WC_LOG_DIR)) {
            return [];
        }

        $files = [];

        foreach (glob(trailingslashit(WC_LOG_DIR) . self::source() . '-*.log') ?: [] as $path) {
            $name = basename($path);

            if (!preg_match('/^' . preg_quote(self::source(), '/') . '-(\d{4}-\d{2}-\d{2})-[a-f0-9]+\.log$/', $name, $matches)) {
                continue;
            }

            $files[] = [
                'name' => $name,
                'date' => $matches[1],
                'size' => filesize($path),
            ];
        }

        usort($files, function ($a, $b) {
            return strcmp($b['date'], $a['date']);
        });

        return $files;
    }

    /**
     * Entries of a file, newest first. The name must be one of files(), so no other file can be read.
     */
    public function read(string $name): ?array
    {
        $file = $this->find($name);

        if (!$file) {
            return null;
        }

        $path = trailingslashit(WC_LOG_DIR) . $file['name'];
        $truncated = $file['size'] > self::MAX_BYTES;
        $content = (string) file_get_contents($path, false, null, $truncated ? $file['size'] - self::MAX_BYTES : 0);

        if ($truncated) {
            // Drop the first line, it may be cut.
            $content = substr($content, (int) strpos($content, "\n") + 1);
        }

        return [
            'file' => $file,
            'truncated' => $truncated,
            'entries' => array_reverse($this->parse($content)),
        ];
    }

    public function path(string $name): ?string
    {
        $file = $this->find($name);

        return $file ? trailingslashit(WC_LOG_DIR) . $file['name'] : null;
    }

    private function find(string $name): ?array
    {
        foreach ($this->files() as $file) {
            if ($file['name'] === $name) {
                return $file;
            }
        }

        return null;
    }

    private function parse(string $content): array
    {
        $entries = [];

        foreach (preg_split('/\r?\n/', $content) as $line) {
            if ($line === '') {
                continue;
            }

            if (!preg_match(self::LINE_PATTERN, $line, $matches)) {
                if ($entries) {
                    $entries[count($entries) - 1]['message'] .= "\n" . SensitiveData::maskText($line);
                }

                continue;
            }

            // WooCommerce adds this context to every message logged with add().
            $message = str_replace(' CONTEXT: {"_legacy":true}', '', $matches[3]);
            // The files written before the masking existed may have the authentication of the requests.
            $message = SensitiveData::maskText($message);

            $timestamp = strtotime($matches[1]);

            $entries[] = [
                // WooCommerce writes the time in UTC, it is shown in the time zone of the store.
                'time' => $timestamp ? wp_date('Y-m-d H:i:s', $timestamp) : $matches[1],
                'level' => $this->level($matches[2], $message),
                'message' => $message,
            ];
        }

        return $entries;
    }

    /**
     * The gateway logs every message with the level of WooCommerce "notice" and writes its own level at the
     * start of the message ("ERROR (request): ..."), that one is the level shown.
     */
    private function level(string $level, string $message): string
    {
        if (preg_match('/^(' . implode('|', self::LEVELS) . ')\b/', $message, $matches)) {
            return strtolower($matches[1]);
        }

        return strtolower($level);
    }
}
