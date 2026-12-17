<div class="px-4 py-2 text-sm border-b border-gray-200 dark:border-white/10 space-y-0.5" data-user-identity>
    <div class="text-gray-500 dark:text-gray-400">Name - <span class="font-medium text-gray-950 dark:text-white">{{ $user->name }}</span></div>
    <div class="text-gray-500 dark:text-gray-400 break-all">Email - <span class="font-medium text-gray-950 dark:text-white">{{ $user->email ?? $user->phone }}</span></div>
    <div class="text-gray-500 dark:text-gray-400">Role - <span class="font-medium text-gray-950 dark:text-white">{{ $user->primaryRole()?->getLabel() }}</span></div>
</div>
