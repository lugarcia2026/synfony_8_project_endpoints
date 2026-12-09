<?php

namespace App\MCP;

final class LogSanitizer
{
    public function sanitize(string $text): string
    {
        $text = preg_replace('/\b(Bearer\s+)\S+/i', '$1[REDACTED]', $text) ?? $text;
        $text = preg_replace('/\b(eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)\b/', '[REDACTED]', $text) ?? $text;
        $text = preg_replace(
            '/\b(authorization|proxy-authorization|cookie|set-cookie|password|passwd|secret|token|api[_-]?key)\b(\s*[=:]\s*)(["\']?[^\s,;"\'}]+)/i',
            '$1$2[REDACTED]',
            $text,
        ) ?? $text;
        $text = preg_replace('/\b[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}\b/', '[REDACTED_EMAIL]', $text) ?? $text;
        $text = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[REDACTED_IP]', $text) ?? $text;

        return str_replace(["\r", "\0"], ' ', trim($text));
    }
}
