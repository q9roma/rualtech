<?php

namespace App\Http\Controllers\Admin;

use App\Admin\Search\CatalogProductFinder;
use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class ProductFinderController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', Product::class);
        return Inertia::render('Admin/ProductFinder');
    }

    public function search(Request $request, CatalogProductFinder $finder)
    {
        Gate::authorize('viewAny', Product::class);
        $data = $request->validate(['query' => ['required','string','min:2','max:200'], 'filters'=>['sometimes','array']]);
        try { return response()->json($finder->search($data['query'],$data['filters']??[])); }
        catch (\RuntimeException $error) { return response()->json(['message'=>'Поиск временно недоступен. Попробуйте ещё раз.'],503); }
    }
}
