<div class="grid">
@forelse($units as $u)
<div class="c"><h3>{{ $u->property->name }} — Unit {{ $u->unit_number }}</h3><small>{{ $u->property->area ? $u->property->area.', ' : '' }}{{ $u->property->city }}</small>
<div style="margin-top:8px;font-size:14px">{{ $u->bedrooms == 0 ? 'Studio' : $u->bedrooms.' bed' }} · {{ $u->bathrooms }} bath @if($u->area_sqm)· {{ rtrim(rtrim($u->area_sqm,'0'),'.') }} m²@endif · {{ $u->furnishing->getLabel() }}</div>
<div class="p">{{ \App\Support\Money::format($u->annual_rent) }} / year</div>
<small>@auth Tenants: apply from your portal @else <a href="{{ route('login') }}">Sign in to apply</a> @endauth</small></div>
@empty<p>No units are available right now.</p>@endforelse
</div>
