<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Loans\AssetRequest;
use App\Models\Asset;
use App\Models\Category;
use App\Services\ActivityLogger;
use App\Services\AssetImportService;
use Illuminate\Http\Request;

/** Route group: can:manage-assets. */
class AssetController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
            'state' => ['nullable', 'in:active,inactive'],
        ]);

        $assets = Asset::with(['category', 'approvedLoans'])->withCount('loans')
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q->where('code', 'like', "%{$term}%")
                ->orWhere('name', 'like', "%{$term}%")->orWhere('location', 'like', "%{$term}%")->orWhere('asset_number', 'like', "%{$term}%")))
            ->when($filters['category'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->when($filters['state'] ?? null, fn ($q, $s) => $q->where('is_active', $s === 'active'))
            ->orderBy('code')->paginate(30)->withQueryString();

        return view('admin.assets.index', ['assets' => $assets, 'categories' => Category::orderBy('name')->get(), 'filters' => $filters]);
    }

    public function create()
    {
        return view('admin.assets.form', ['asset' => new Asset(['is_active' => true]), 'categories' => Category::orderBy('name')->get()]);
    }

    public function store(AssetRequest $request)
    {
        $asset = Asset::create($request->validated());
        ActivityLogger::audit('asset.created', $asset, null, $asset->only($asset->getFillable()));

        return redirect()->route('admin.assets.index')->with('status', "{$asset->code} added.");
    }

    public function edit(Asset $asset)
    {
        return view('admin.assets.form', ['asset' => $asset, 'categories' => Category::orderBy('name')->get()]);
    }

    public function update(AssetRequest $request, Asset $asset)
    {
        $old = $asset->only($asset->getFillable());
        $asset->update($request->validated());
        ActivityLogger::audit('asset.updated', $asset, $old, $asset->only($asset->getFillable()));

        return redirect()->route('admin.assets.index')->with('status', "{$asset->code} saved.");
    }

    /** Assets with loan history are deactivated instead, so the history keeps its asset. */
    public function destroy(Asset $asset)
    {
        if ($asset->loans()->exists()) {
            $asset->update(['is_active' => false]);
            ActivityLogger::audit('asset.deactivated', $asset, ['is_active' => true], ['is_active' => false], 'Delete requested; asset has loan history');

            return back()->with('status', "{$asset->code} has loan history, so it was deactivated instead of deleted.");
        }

        ActivityLogger::audit('asset.deleted', $asset, $asset->only($asset->getFillable()));
        $asset->delete();

        return back()->with('status', "{$asset->code} deleted.");
    }

    public function importForm()
    {
        return view('admin.assets.import', ['columns' => AssetImportService::COLUMNS]);
    }

    public function import(Request $request, AssetImportService $importer)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);
        $result = $importer->import($request->file('file')->getRealPath());
        ActivityLogger::audit('asset.imported', null, null, ['created' => $result['created'], 'updated' => $result['updated'], 'errors' => count($result['errors'])]);

        return redirect()->route('admin.assets.import')->with('result', $result);
    }
}
