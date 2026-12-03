<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Loan;
use Illuminate\Http\Request;

class AssetCatalogController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'category' => ['nullable', 'integer']]);

        $assets = Asset::active()->with(['category', 'approvedLoans'])
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('code', 'like', "%{$term}%")
                ->orWhere('name', 'like', "%{$term}%")->orWhere('location', 'like', "%{$term}%")))
            ->when($filters['category'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->orderBy('code')->paginate(30)->withQueryString();

        return view('assets.index', ['assets' => $assets, 'categories' => Category::orderBy('name')->get(), 'filters' => $filters]);
    }

    public function show(Request $request, Asset $asset)
    {
        abort_unless($asset->is_active || $request->user()->can('manage-assets'), 404);

        $start = today()->startOfMonth();
        $end = $start->copy()->addMonths(2)->subDay();
        $bookings = Loan::with('user')->where('asset_id', $asset->id)->overlapping(today(), $end)->orderBy('date_out')->get();

        // Day => approved | pending, for the two-month calendar. An overdue loan fills days up to today.
        $days = [];
        foreach ($bookings as $loan) {
            $last = $loan->isOverdue() ? today() : $loan->expected_return;
            for ($d = $loan->date_out->max($start); $d->lte($last) && $d->lte($end); $d = $d->copy()->addDay()) {
                $days[$d->toDateString()] = ($days[$d->toDateString()] ?? null) === 'approved' ? 'approved' : $loan->status;
            }
        }

        return view('assets.show', [
            'asset' => $asset->load('category', 'approvedLoans'),
            'bookings' => $bookings,
            'days' => $days,
            'months' => [$start, $start->copy()->addMonth()],
            'showBorrower' => $request->user()->can('approve-loans'),
        ]);
    }
}
