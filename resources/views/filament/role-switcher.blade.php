@php($held = $user->heldRoles())
@if (count($held) > 1)
    <div class="flex items-center gap-1 text-sm" data-role-switcher>
        <span class="hidden sm:inline text-gray-500 dark:text-gray-400">Acting as</span>
        @foreach ($held as $r)
            @if ($r === $user->primaryRole())
                <span class="rounded-full bg-primary-600 px-3 py-1 text-xs font-semibold text-white">{{ $r->getLabel() }}</span>
            @else
                <form method="POST" action="{{ route('role.switch', $r->value) }}">
                    @csrf
                    <button type="submit" class="rounded-full border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-100 dark:border-white/20 dark:text-gray-200 dark:hover:bg-white/10" title="Switch to {{ $r->getLabel() }}">Switch to {{ $r->getLabel() }}</button>
                </form>
            @endif
        @endforeach
    </div>
@endif
