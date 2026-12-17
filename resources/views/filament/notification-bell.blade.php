<a href="{{ $url }}" title="Notifications" class="relative inline-flex items-center justify-center p-2 text-gray-500 hover:text-primary-600 dark:text-gray-400" aria-label="Notifications">
    <x-filament::icon icon="heroicon-o-bell" class="h-6 w-6" />
    @if ($count)
        <span class="absolute top-0 right-0 inline-flex items-center justify-center rounded-full bg-danger-600 text-white text-[10px] font-semibold min-w-4 h-4 px-1">{{ $count > 99 ? '99+' : $count }}</span>
    @endif
</a>
