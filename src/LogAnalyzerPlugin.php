<?php

namespace Julijerry\LogAnalyzer;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Schemas\Components\Utilities\Get;

class LogAnalyzerPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'log-analyzer';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        if ($panel->getId() === 'server') {
            $panel->discoverPages(
                in: plugin_path($this->getId(), "src/Filament/{$id}/Pages"),
                for: "Julijerry\\LogAnalyzer\\Filament\\{$id}\\Pages",
            );
        }
    }

    public function boot(Panel $panel): void
    {
        //
    }

    public function getSettingsFormData(): array
    {
        $currentSort = config('log-analyzer.navigation_sort');

        return [
            'provider' => config('log-analyzer.provider', 'gemini'),
            'api_key' => config('log-analyzer.api_key') ?: config('log-analyzer.gemini_api_key'),
            'base_url' => config('log-analyzer.base_url', 'https://api.openai.com/v1'),
            'model' => config('log-analyzer.model', 'gemini-3.5-flash'),
            'custom_model' => config('log-analyzer.custom_model'),
            'navigation_position' => $this->resolveNavigationPosition($currentSort),
            'navigation_sort' => $currentSort,
            'redact_secrets' => (bool) config('log-analyzer.redact_secrets', true),
            'filter_context' => (bool) config('log-analyzer.filter_context', true),
            'context_lines' => (int) config('log-analyzer.context_lines', 5),
        ];
    }

    public function getSettingsForm(): array
    {
        return [
            Select::make('provider')
                ->label('AI Provider')
                ->options(collect(config('log-analyzer.providers', []))
                    ->mapWithKeys(fn (array $provider, string $key) => [$key => $provider['label'] ?? $key])
                    ->all())
                ->required()
                ->live()
                ->afterStateUpdated(function (callable $set, ?string $state): void {
                    if ($state === 'openai_compatible') {
                        $set('model', 'custom');

                        return;
                    }

                    $models = array_keys(config("log-analyzer.providers.{$state}.models", []));
                    $set('model', $models[0] ?? 'custom');
                })
                ->default(fn () => config('log-analyzer.provider', 'gemini')),

            TextInput::make('api_key')
                ->label('API Key')
                ->password()
                ->revealable()
                ->required()
                ->default(fn () => config('log-analyzer.api_key') ?: config('log-analyzer.gemini_api_key')),

            TextInput::make('base_url')
                ->label('Base URL')
                ->helperText('OpenAI-compatible API base URL, e.g. https://api.openai.com/v1')
                ->url()
                ->visible(fn (Get $get) => $get('provider') === 'openai_compatible')
                ->required(fn (Get $get) => $get('provider') === 'openai_compatible')
                ->default(fn () => config('log-analyzer.base_url', 'https://api.openai.com/v1')),

            Select::make('model')
                ->label('AI Model')
                ->options(fn (Get $get) => $this->modelOptionsForProvider($get('provider') ?? 'gemini'))
                ->required()
                ->live()
                ->default(fn () => config('log-analyzer.model', 'gemini-3.5-flash')),

            TextInput::make('custom_model')
                ->label('Custom Model')
                ->helperText('Exact model id for the selected provider (e.g. gpt-5.6-luna or gemini-3.5-flash)')
                ->visible(fn (Get $get) => ($get('model') ?? '') === 'custom' || ($get('provider') ?? '') === 'openai_compatible')
                ->required(fn (Get $get) => ($get('model') ?? '') === 'custom' || ($get('provider') ?? '') === 'openai_compatible')
                ->default(fn () => config('log-analyzer.custom_model')),

            Select::make('navigation_position')
                ->label('Sidebar Navigation Position')
                ->options([
                    'top' => 'Top (Above Console)',
                    'after_console' => 'After Console',
                    'after_files' => 'After Files',
                    'bottom' => 'Bottom (Below Settings & Webhooks)',
                    'custom' => 'Custom position number…',
                ])
                ->required()
                ->live()
                ->afterStateUpdated(function (callable $set, ?string $state): void {
                    if ($state === 'top') {
                        $set('navigation_sort', -1);
                    } elseif ($state === 'after_console') {
                        $set('navigation_sort', 1);
                    } elseif ($state === 'after_files') {
                        $set('navigation_sort', 2);
                    } elseif ($state === 'bottom') {
                        $set('navigation_sort', 100);
                    }
                })
                ->default(fn () => $this->resolveNavigationPosition(config('log-analyzer.navigation_sort')))
                ->helperText('Position of Log Analyzer in the left server sidebar navigation.'),

            TextInput::make('navigation_sort')
                ->label('Custom Sort Number')
                ->helperText('Exact sort order integer. Lower numbers appear higher up (e.g. -1 for top, 1 for after Console, 100 for bottom).')
                ->numeric()
                ->visible(fn (Get $get) => ($get('navigation_position') ?? '') === 'custom')
                ->required(fn (Get $get) => ($get('navigation_position') ?? '') === 'custom')
                ->default(fn () => config('log-analyzer.navigation_sort')),

            Toggle::make('redact_secrets')
                ->label('Redact Secrets & IPs')
                ->helperText('Automatically mask IP addresses, passwords, RCON credentials, tokens, API keys, webhooks, DB URLs, and emails before sending logs to the AI provider.')
                ->default(fn () => (bool) config('log-analyzer.redact_secrets', true)),

            Toggle::make('filter_context')
                ->label('Filter Relevant Log Context')
                ->helperText('Send only ERROR, WARN, Exception, and crash lines with surrounding context lines instead of the full log.')
                ->live()
                ->default(fn () => (bool) config('log-analyzer.filter_context', true)),

            TextInput::make('context_lines')
                ->label('Context Lines')
                ->helperText('Number of lines before and after each matched error/warning line to include (0–50).')
                ->numeric()
                ->minValue(0)
                ->maxValue(50)
                ->visible(fn (Get $get) => (bool) ($get('filter_context') ?? true))
                ->required(fn (Get $get) => (bool) ($get('filter_context') ?? true))
                ->default(fn () => (int) config('log-analyzer.context_lines', 5)),
        ];
    }

    public function saveSettings(array $data): void
    {
        $model = $data['model'] ?? 'custom';
        $customModel = $data['custom_model'] ?? null;

        if (($data['provider'] ?? '') === 'openai_compatible') {
            $model = 'custom';
        }

        $position = $data['navigation_position'] ?? 'top';
        $navigationSort = match ($position) {
            'top' => -1,
            'after_console' => 1,
            'after_files' => 2,
            'bottom' => 100,
            'custom' => isset($data['navigation_sort']) && $data['navigation_sort'] !== ''
                ? (int) $data['navigation_sort']
                : null,
            default => -1,
        };

        $payload = [
            'LOG_ANALYZER_PROVIDER' => $data['provider'],
            'LOG_ANALYZER_API_KEY' => $data['api_key'],
            'LOG_ANALYZER_MODEL' => $model,
            'LOG_ANALYZER_CUSTOM_MODEL' => $customModel ?? '',
            'LOG_ANALYZER_NAVIGATION_SORT' => $navigationSort !== null ? (string) $navigationSort : '',
            'LOG_ANALYZER_REDACT_SECRETS' => ! empty($data['redact_secrets']) ? 'true' : 'false',
            'LOG_ANALYZER_FILTER_CONTEXT' => ! empty($data['filter_context']) ? 'true' : 'false',
            'LOG_ANALYZER_CONTEXT_LINES' => (string) max(0, min(50, (int) ($data['context_lines'] ?? 5))),
        ];

        if (($data['provider'] ?? '') === 'openai_compatible') {
            $payload['LOG_ANALYZER_BASE_URL'] = $data['base_url'] ?? 'https://api.openai.com/v1';
        }

        // Keep legacy env in sync for older installs
        if (($data['provider'] ?? '') === 'gemini') {
            $payload['GEMINI_API_KEY'] = $data['api_key'];
        }

        $this->writeToEnvironment($payload);

        Notification::make()
            ->title('Settings saved')
            ->success()
            ->send();
    }

    protected function modelOptionsForProvider(string $provider): array
    {
        $models = config("log-analyzer.providers.{$provider}.models", []);

        return array_merge($models, ['custom' => 'Custom model…']);
    }

    public function resolveNavigationPosition(?int $sort): string
    {
        if ($sort === null || $sort === -1) {
            return 'top';
        }

        return match ($sort) {
            1 => 'after_console',
            2 => 'after_files',
            100 => 'bottom',
            default => 'custom',
        };
    }
}
