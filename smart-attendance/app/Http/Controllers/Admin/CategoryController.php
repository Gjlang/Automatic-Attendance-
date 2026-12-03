<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Loans\CategoryRequest;
use App\Models\Category;
use App\Services\ActivityLogger;

/** Route group: can:manage-assets. Add and rename only; a category with assets can't be removed. */
class CategoryController extends Controller
{
    public function index()
    {
        return view('admin.categories', ['categories' => Category::withCount('assets')->orderBy('name')->get()]);
    }

    public function store(CategoryRequest $request)
    {
        $category = Category::create($request->validated());
        ActivityLogger::audit('asset-category.created', $category, null, ['name' => $category->name]);

        return back()->with('status', "Category {$category->name} added.");
    }

    public function update(CategoryRequest $request, Category $category)
    {
        $old = $category->name;
        $category->update($request->validated());
        ActivityLogger::audit('asset-category.renamed', $category, ['name' => $old], ['name' => $category->name]);

        return back()->with('status', "Renamed to {$category->name}.");
    }
}
