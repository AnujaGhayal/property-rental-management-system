<?php

namespace App\Http\Controllers;

use App\Models\Unit;
use Illuminate\Http\Request;

class PublicController extends Controller
{
    public function home()
    {
        return view('public.home', ['units' => Unit::searchable()->with('property')->latest()->limit(6)->get()]);
    }

    /** Public listing: only available units in VERIFIED properties. */
    public function listings(Request $request)
    {
        $q = Unit::searchable()->with('property', 'building')
            ->when($request->city, fn ($q, $c) => $q->whereHas('property', fn ($p) => $p->where('city', 'like', '%'.$c.'%')))
            ->when($request->bedrooms !== null && $request->bedrooms !== '', fn ($q) => $q->where('bedrooms', $request->bedrooms))
            ->when($request->max_rent, fn ($q, $v) => $q->where('annual_rent', '<=', $v));
        return view('public.listings', ['units' => $q->orderBy('annual_rent')->paginate(12)->withQueryString()]);
    }
}
