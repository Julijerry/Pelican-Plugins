<?php

namespace Julijerry\LogAnalyzer\Services;

class LogSanitizerService
{
    protected const FALLBACK_TAIL_LINES = 100;

    /**
     * Prepare a log string for AI analysis by optionally redacting secrets
     * and extracting only relevant error/warning lines with context.
     *
     * @return array{content: string, redacted_count: int, filtered: bool, original_lines: int, sent_lines: int}
     */
    public function prepare(
        string $logContent,
        bool $redactSecrets = true,
        bool $filterContext = true,
        int $contextLines = 5,
    ): array {
        $normalized = str_replace(["\r\n", "\r"], "\n", $logContent);
        $originalLines = $normalized === '' ? 0 : count(explode("\n", $normalized));

        $content = $normalized;
        $filtered = false;

        if ($filterContext && $originalLines > 0) {
            [$content, $filtered] = $this->extractRelevantContext($content, max(0, $contextLines));
        }

        $redactedCount = 0;
        if ($redactSecrets && $content !== '') {
            [$content, $redactedCount] = $this->redact($content);
        }

        $sentLines = $content === '' ? 0 : count(explode("\n", $content));

        return [
            'content' => $content,
            'redacted_count' => $redactedCount,
            'filtered' => $filtered,
            'original_lines' => $originalLines,
            'sent_lines' => $sentLines,
        ];
    }

    /**
     * Mask sensitive values such as IP addresses, passwords, tokens, API keys,
     * webhook URLs, connection-string credentials, and emails.
     *
     * @return array{0: string, 1: int}
     */
    public function redact(string $text): array
    {
        $total = 0;

        $patterns = [
            // Connection URLs with embedded credentials (mysql://user:pass@host, redis://:pass@host, etc.)
            [
                'pattern' => '/\b((?:mysql|postgres(?:ql)?|mongodb(?:\+srv)?|redis|rediss|amqp|amqps|mariadb|ftp|sftp):\/\/)[^\s\/@]+@/i',
                'replacement' => '$1[REDACTED_CREDENTIALS]@',
            ],
            // Discord webhook URLs
            [
                'pattern' => '/https?:\/\/(?:ptb\.|canary\.)?discord(?:app)?\.com\/api\/webhooks\/\d+\/[A-Za-z0-9._-]+/i',
                'replacement' => '[REDACTED_WEBHOOK]',
            ],
            // Authorization Bearer headers
            [
                'pattern' => '/(Authorization\s*:\s*Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i',
                'replacement' => '$1[REDACTED_TOKEN]',
            ],
            // Common API key formats (OpenAI/Anthropic sk-..., Google AIza..., GitHub ghp_/gho_..., Slack xox..., AWS AKIA...)
            [
                'pattern' => '/\b(?:sk-(?:ant-|proj-)?[A-Za-z0-9_-]{16,}|AIza[0-9A-Za-z_-]{20,}|gh[pousr]_[A-Za-z0-9]{20,}|xox[baprs]-[A-Za-z0-9-]{10,}|AKIA[0-9A-Z]{16})\b/',
                'replacement' => '[REDACTED_API_KEY]',
            ],
            // Key/value secrets in config or log lines (key=value, key: value, "key": "value")
            [
                'pattern' => '/((?:["\']?)(?:rcon[._-]?password|db[._-]?password|mysql[._-]?password|database[._-]?url|passwd|password|pwd|api[._-]?key|auth[._-]?token|access[._-]?token|secret[._-]?key|client[._-]?secret|private[._-]?key|secret|token)(?:["\']?)\s*[:=]\s*)(?:"([^"\r\n]*)"|\'([^\'\r\n]*)\'|([^\s,;"\'\]]+))/i',
                'replacement' => '$1[REDACTED_SECRET]',
            ],
            // Email addresses
            [
                'pattern' => '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/',
                'replacement' => '[REDACTED_EMAIL]',
            ],
            // Public / private IPv4 addresses (keep 127.0.0.1 and 0.0.0.0 for bind-address diagnostics)
            [
                'pattern' => '/\b(?!127\.0\.0\.1\b|0\.0\.0\.0\b)(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b/',
                'replacement' => '[REDACTED_IP]',
            ],
            // Bracketed IPv6 addresses (keep [::] and [::1])
            [
                'pattern' => '/\[(?!::1\]|::\])(?:[0-9a-fA-F]{0,4}:){2,7}[0-9a-fA-F]{0,4}\]/',
                'replacement' => '[REDACTED_IP]',
            ],
        ];

        foreach ($patterns as $rule) {
            $count = 0;
            $updated = preg_replace($rule['pattern'], $rule['replacement'], $text, -1, $count);
            if ($updated !== null) {
                $text = $updated;
                $total += $count;
            }
        }

        return [$text, $total];
    }

    /**
     * Extract only lines matching crash/error/warning indicators along with
     * surrounding context lines. Falls back to the tail if nothing matches.
     *
     * @return array{0: string, 1: bool}
     */
    public function extractRelevantContext(string $text, int $contextLines = 5): array
    {
        $lines = explode("\n", $text);
        $lineCount = count($lines);

        if ($lineCount <= ($contextLines * 2 + 10)) {
            return [$text, false];
        }

        $matchPattern = '/(?:'
            . '\b(?:FATAL|SEVERE|ERROR|ERR|CRITICAL|CRIT|PANIC|CRASH|WARN|WARNING)\b'
            . '|\b(?:Exception|Error|Throwable|Traceback|Segmentation fault|OutOfMemoryError|OOM|NullPointerException|StackOverflowError)\b'
            . '|^\s+at\s+[\w.$<>]+\('
            . '|^\s*Caused by:'
            . '|\b(?:failed to|cannot bind|permission denied|connection refused|timed out|killed|segfault|unhandled|exit code [1-9])\b'
            . ')/i';

        $matchedIndices = [];
        foreach ($lines as $index => $line) {
            if (preg_match($matchPattern, $line) === 1) {
                $matchedIndices[] = $index;
            }
        }

        if ($matchedIndices === []) {
            if ($lineCount > self::FALLBACK_TAIL_LINES) {
                $tail = array_slice($lines, -self::FALLBACK_TAIL_LINES);

                return [implode("\n", $tail), true];
            }

            return [$text, false];
        }

        // Build merged [start, end] windows around matched lines
        $ranges = [];
        foreach ($matchedIndices as $index) {
            $start = max(0, $index - $contextLines);
            $end = min($lineCount - 1, $index + $contextLines);

            if ($ranges === [] || $start > $ranges[count($ranges) - 1][1] + 1) {
                $ranges[] = [$start, $end];
            } else {
                $ranges[count($ranges) - 1][1] = max($ranges[count($ranges) - 1][1], $end);
            }
        }

        // If the merged windows cover almost everything, return original text
        $selectedCount = 0;
        foreach ($ranges as [$start, $end]) {
            $selectedCount += ($end - $start + 1);
        }
        if ($selectedCount >= $lineCount) {
            return [$text, false];
        }

        $chunks = [];
        foreach ($ranges as [$start, $end]) {
            $chunks[] = implode("\n", array_slice($lines, $start, $end - $start + 1));
        }

        return [implode("\n...\n", $chunks), true];
    }
}
