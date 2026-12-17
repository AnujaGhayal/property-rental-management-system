<div class="px-4 py-2 text-sm border-b border-gray-200 dark:border-white/10">
    <div class="font-medium text-gray-950 dark:text-white">{{ $user->primaryRole()?->getLabel() }}</div>
    <div class="text-gray-500 dark:text-gray-400 break-all">{{ $user->email ?? $user->phone }}</div>
</div>
