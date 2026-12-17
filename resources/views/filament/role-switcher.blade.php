@php($held = $user->heldRoles())
@if (count($held) > 1)
    <div data-role-switcher style="display:flex;align-items:center;gap:6px;margin-right:10px;font-size:12px;white-space:nowrap;">
        <span style="color:#6b7280;">Acting as</span>
        @foreach ($held as $r)
            @if ($r === $user->primaryRole())
                <span style="background:#2563eb;color:#fff;border-radius:9999px;padding:3px 12px;font-weight:600;">{{ $r->getLabel() }}</span>
            @else
                <form method="POST" action="{{ route('role.switch', $r->value) }}" style="margin:0;">
                    @csrf
                    <button type="submit" title="Switch to {{ $r->getLabel() }}" style="border:1px solid #9ca3af;color:#374151;background:transparent;border-radius:9999px;padding:3px 12px;font-weight:500;cursor:pointer;">Switch to {{ $r->getLabel() }}</button>
                </form>
            @endif
        @endforeach
    </div>
@endif
