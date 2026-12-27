<x-filament-panels::page>
    <div class="flex items-center justify-between">
        <div class="flex items-center gap-2 text-sm text-gray-500 dark:text-gray-400">
            <x-heroicon-o-signal class="w-4 h-4 text-green-500 animate-pulse" />
            <span>Live updates every 10 seconds</span>
        </div>
        <div class="text-sm text-gray-500 dark:text-gray-400">
            Last update: <span x-data="{ time: new Date().toLocaleTimeString() }" x-text="time" x-init="setInterval(() => time = new Date().toLocaleTimeString(), 1000)"></span>
        </div>
    </div>
</x-filament-panels::page>
