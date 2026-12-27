<?php

namespace Julijerry\LogAnalyzer\Filament\Server\Pages;

use App\Models\Server;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Http;
use Julijerry\LogAnalyzer\Services\LogAnalyzerService;
use Throwable;

class LogAnalyzerPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Log Analyzer';

    protected string $view = 'log-analyzer::filament.server.pages.log-analyzer-page';

    protected static ?string $slug = 'log-analyzer';

    public ?string $analysisResult = null;

    /** @var array{redacted_count: int, filtered: bool, original_lines: int, sent_lines: int}|null */
    public ?array $analysisMeta = null;

    public static function getNavigationSort(): ?int
    {
        $sort = config('log-analyzer.navigation_sort');

        return $sort !== null && $sort !== '' ? (int) $sort : null;
    }

    public function getTitle(): string
    {
        return 'Log Analyzer';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('analyze')
                ->label('Analyze Log')
                ->icon('heroicon-o-sparkles')
                ->action('analyzeLog'),
        ];
    }

    public function analyzeLog(): void
    {
        /** @var Server|null $server */
        $server = Filament::getTenant();

        if (! $server) {
            Notification::make()
                ->title('Server not found')
                ->danger()
                ->send();

            return;
        }

        try {
            $logs = Http::daemon($server->node)
                ->timeout(15)
                ->get("/api/servers/{$server->uuid}/logs")
                ->throw()
                ->json('data');

            $logText = is_array($logs) ? implode(PHP_EOL, $logs) : (string) ($logs ?? '');

            if (trim($logText) === '') {
                $this->analysisResult = null;
                $this->analysisMeta = null;

                Notification::make()
                    ->title('No logs available to analyze')
                    ->body('The server returned an empty log output.')
                    ->warning()
                    ->send();

                return;
            }

            $analyzer = app(LogAnalyzerService::class);
            $response = $analyzer->analyzeWithMeta($logText);
            $this->analysisResult = $response['result'];
            $this->analysisMeta = $response['meta'];

            Notification::make()
                ->title('Analysis complete')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Failed to analyze the log')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }
}
