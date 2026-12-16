<x-filament-widgets::widget>
    <div style="display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(260px,1fr))">
        <a href="{{ $searchUrl }}" style="display:block;text-decoration:none;color:#fff;background:linear-gradient(135deg,#0f766e,#14b8a6);border-radius:16px;padding:24px;box-shadow:0 4px 14px rgba(15,118,110,.25)">
            <div style="font-size:30px">🔍</div>
            <div style="font-size:20px;font-weight:700;margin-top:6px">Search for a property</div>
            <div style="opacity:.9;font-size:14px;margin-top:4px">Browse verified, available units and apply online.</div>
        </a>
        <a href="{{ $addUrl }}" style="display:block;text-decoration:none;color:#fff;background:linear-gradient(135deg,#1d4ed8,#3b82f6);border-radius:16px;padding:24px;box-shadow:0 4px 14px rgba(29,78,216,.25)">
            <div style="font-size:30px">➕</div>
            <div style="font-size:20px;font-weight:700;margin-top:6px">Add a property</div>
            <div style="opacity:.9;font-size:14px;margin-top:4px">Propose a property to its landlord for approval.</div>
        </a>
    </div>
</x-filament-widgets::widget>
