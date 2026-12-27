<x-filament-panels::page>
    <div wire:loading wire:target="analyzeLog" class="w-full">
        <x-filament::section>
            <div class="flex items-center gap-3 text-sm text-gray-500 dark:text-gray-400">
                <x-filament::loading-indicator class="h-5 w-5" />
                <span>Analyzing server log…</span>
            </div>
        </x-filament::section>
    </div>

    <div wire:loading.remove wire:target="analyzeLog" class="w-full">
        @if (filled($analysisResult))
            <x-filament::section heading="Analysis Result">
                <div class="whitespace-pre-wrap text-sm leading-relaxed text-gray-700 dark:text-gray-200">
                    {{ $analysisResult }}
                </div>
            </x-filament::section>
        @else
            <x-filament::section>
                <div class="text-sm text-gray-500 dark:text-gray-400">
                    Click <strong>Analyze Log</strong> in the top right to fetch the latest server log and get an AI-powered summary of any crashes or errors.
                </div>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
