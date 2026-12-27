<?php

namespace Julijerry\LogAnalyzer\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class LogAnalyzerService
{
    protected const MAX_INPUT_CHARS = 12000;

    protected const MAX_OUTPUT_CHARS = 1200;

    protected const HTTP_TIMEOUT_SECONDS = 30;

    protected string $provider;

    protected ?string $apiKey;

    protected ?string $baseUrl;

    protected LogSanitizerService $sanitizer;

    public function __construct(?LogSanitizerService $sanitizer = null)
    {
        $this->provider = (string) config('log-analyzer.provider', 'gemini');
        $this->apiKey = config('log-analyzer.api_key') ?: config('log-analyzer.gemini_api_key');
        $this->baseUrl = rtrim((string) config('log-analyzer.base_url', 'https://api.openai.com/v1'), '/');
        $this->sanitizer = $sanitizer ?? new LogSanitizerService();
    }

    public function analyze(string $logContent, ?string $model = null): string
    {
        return $this->analyzeWithMeta($logContent, $model)['result'];
    }

    /**
     * @return array{result: string, meta: array{redacted_count: int, filtered: bool, original_lines: int, sent_lines: int}}
     */
    public function analyzeWithMeta(string $logContent, ?string $model = null): array
    {
        $emptyMeta = [
            'redacted_count' => 0,
            'filtered' => false,
            'original_lines' => 0,
            'sent_lines' => 0,
        ];

        if (empty($this->apiKey)) {
            return ['result' => 'API key is not configured.', 'meta' => $emptyMeta];
        }

        $modelToUse = $this->resolveModel($model);
        if ($modelToUse === '') {
            return ['result' => 'No AI model is configured.', 'meta' => $emptyMeta];
        }

        $prepared = $this->sanitizer->prepare(
            logContent: $logContent,
            redactSecrets: (bool) config('log-analyzer.redact_secrets', true),
            filterContext: (bool) config('log-analyzer.filter_context', true),
            contextLines: (int) config('log-analyzer.context_lines', 5),
        );

        $logTail = $this->truncateInput($prepared['content']);
        $prompt = "Analyze the following server log. If a crash or error is found, summarize the cause and give a concrete solution in max 5 short sentences. If no crash is found, say so in one sentence. Be brief and direct.\n\n" . $logTail;

        $result = match ($this->provider) {
            'gemini' => $this->analyzeWithGemini($prompt, $modelToUse),
            'openai', 'openai_compatible' => $this->analyzeWithOpenAI($prompt, $modelToUse),
            'anthropic' => $this->analyzeWithAnthropic($prompt, $modelToUse),
            default => "Unsupported AI provider: {$this->provider}",
        };

        return [
            'result' => $result,
            'meta' => [
                'redacted_count' => $prepared['redacted_count'],
                'filtered' => $prepared['filtered'],
                'original_lines' => $prepared['original_lines'],
                'sent_lines' => $prepared['sent_lines'],
            ],
        ];
    }

    public function resolveModel(?string $model = null): string
    {
        $selected = $model ?? config('log-analyzer.model', 'gemini-3.5-flash');

        if ($selected === 'custom' || $this->provider === 'openai_compatible') {
            return (string) (config('log-analyzer.custom_model') ?: '');
        }

        return (string) $selected;
    }

    protected function analyzeWithGemini(string $prompt, string $model): string
    {
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';

        $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
            ->withHeaders([
                'x-goog-api-key' => $this->apiKey,
                'Content-Type' => 'application/json',
            ])
            ->post($endpoint, [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ],
            ]);

        if ($response->failed()) {
            return 'Failed to analyze the log (HTTP ' . $response->status() . '): ' . $this->truncate($response->body());
        }

        return $this->truncate((string) $response->json('candidates.0.content.parts.0.text', 'No suggestion found.'));
    }

    protected function analyzeWithOpenAI(string $prompt, string $model): string
    {
        $baseUrl = $this->provider === 'openai'
            ? 'https://api.openai.com/v1'
            : $this->baseUrl;

        $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
            ->withToken($this->apiKey)
            ->acceptJson()
            ->post("{$baseUrl}/chat/completions", [
                'model' => $model,
                'messages' => [
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => 0.2,
            ]);

        if ($response->failed()) {
            return 'Failed to analyze the log (HTTP ' . $response->status() . '): ' . $this->truncate($response->body());
        }

        return $this->truncate((string) $response->json('choices.0.message.content', 'No suggestion found.'));
    }

    protected function analyzeWithAnthropic(string $prompt, string $model): string
    {
        $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
            ->withHeaders([
                'x-api-key' => $this->apiKey,
                'anthropic-version' => '2023-06-01',
                'Content-Type' => 'application/json',
            ])
            ->post('https://api.anthropic.com/v1/messages', [
                'model' => $model,
                'max_tokens' => 1024,
                'messages' => [
                    ['role' => 'user', 'content' => $prompt],
                ],
            ]);

        if ($response->failed()) {
            return 'Failed to analyze the log (HTTP ' . $response->status() . '): ' . $this->truncate($response->body());
        }

        $parts = $response->json('content', []);
        $text = collect($parts)
            ->where('type', 'text')
            ->pluck('text')
            ->filter()
            ->implode("\n");

        return $this->truncate($text !== '' ? $text : 'No suggestion found.');
    }

    protected function truncateInput(string $logContent): string
    {
        if (Str::length($logContent) > self::MAX_INPUT_CHARS) {
            return Str::substr($logContent, -self::MAX_INPUT_CHARS);
        }

        return $logContent;
    }

    protected function truncate(string $result): string
    {
        $trimmed = trim($result);

        if (Str::length($trimmed) > self::MAX_OUTPUT_CHARS) {
            return Str::substr($trimmed, 0, self::MAX_OUTPUT_CHARS) . '...';
        }

        return $trimmed;
    }
}
