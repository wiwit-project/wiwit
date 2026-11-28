@php
    $rows = $this->getGrid();
    $weeks = count($rows[0]['cells'] ?? []);

    $shade = fn(int $level): string => match ($level) {
        1 => 'bg-rose-100 dark:bg-rose-950',
        2 => 'bg-rose-200 dark:bg-rose-900',
        3 => 'bg-rose-400 dark:bg-rose-700',
        4 => 'bg-rose-600 dark:bg-rose-500',
        default => 'bg-gray-100 dark:bg-white/5',
    };

    $text = fn(int $level): string => match ($level) {
        1, 2 => 'text-rose-900 dark:text-rose-100',
        3 => 'text-rose-950 dark:text-white',
        4 => 'text-white dark:text-rose-950',
        default => 'text-gray-600 dark:text-gray-400',
    };
@endphp

<x-filament-widgets::widget>
    <x-filament::section heading="When you spend" description="This month">
        <div class="@container w-full max-w-4xl">
            <div class="space-y-0.5 sm:space-y-1">
                <div class="grid gap-0.5 text-[0.6875rem] text-gray-500 sm:gap-1 sm:text-xs dark:text-gray-400"
                    style="grid-template-columns: 2rem repeat({{ $weeks }}, minmax(0, 1fr));">
                    <div></div>

                    @for ($week = 1; $week <= $weeks; $week++)
                        <div class="text-center">
                            <span class="sm:hidden">W{{ $week }}</span>
                            <span class="hidden sm:inline">Week {{ $week }}</span>
                        </div>
                    @endfor
                </div>

                @foreach ($rows as $row)
                    <div class="grid items-center gap-0.5 sm:gap-1"
                        style="grid-template-columns: 2rem repeat({{ $weeks }}, minmax(0, 1fr));">
                        <div class="text-[0.6875rem] text-gray-500 sm:text-xs dark:text-gray-400">
                            {{ $row['label'] }}
                        </div>

                        @foreach ($row['cells'] as $cell)
                            @if ($cell === null)
                                <div class="h-6 rounded-sm bg-transparent sm:h-7 sm:rounded-md"></div>
                            @else
                                <div @class([
                                    'flex h-6 items-center gap-1 rounded-sm px-1.5 tabular-nums sm:h-7 sm:rounded-md @xl:px-2',
                                    $shade($cell['level']),
                                    $text($cell['level']),
                                    'ring-2 ring-inset ring-gray-950 dark:ring-white' => $cell['isToday'],
                                ])>
                                    <span @class([
                                        'text-[0.625rem] leading-none @xl:text-[0.6875rem]',
                                        'font-medium' => !$cell['isToday'],
                                        'font-bold' => $cell['isToday'],
                                    ])>{{ $cell['day'] }}</span>

                                    @if ($cell['amount'] !== null)
                                        <span class="ms-auto hidden text-xs font-semibold leading-none @xl:inline">
                                            {{ $cell['amount'] }}
                                        </span>
                                    @endif
                                </div>
                            @endif
                        @endforeach
                    </div>
                @endforeach
            </div>

            <div class="flex items-center justify-end gap-2 pt-2 text-xs text-gray-500 dark:text-gray-400">
                <span>Less</span>
                @foreach ([0, 1, 2, 3, 4] as $level)
                    <span class="h-3 w-3 rounded-sm {{ $shade($level) }}"></span>
                @endforeach
                <span>More</span>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
