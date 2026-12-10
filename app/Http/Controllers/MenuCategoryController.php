<?php

namespace App\Http\Controllers;

use App\Enums\Cuisine;
use App\Enums\Department;
use App\Http\Requests\StoreMenuCategoryRequest;
use App\Http\Requests\UpdateMenuCategoryRequest;
use App\Models\MenuCategory;
use App\Support\CurrentDepartment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MenuCategoryController extends Controller
{
    public function index(Request $request): Response
    {
        $showArchived = $request->boolean('archived');

        $categories = MenuCategory::withCount('menuItems')
            ->when($showArchived, fn ($query) => $query->onlyTrashed())
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return Inertia::render('MenuCategories/Index', [
            'categories' => $categories,
            'showArchived' => $showArchived,
            'archivedCount' => MenuCategory::onlyTrashed()->count(),
            'cuisineOptions' => $this->cuisineOptions(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('MenuCategories/Create', [
            'existingCategories' => MenuCategory::orderBy('sort_order')->orderBy('name')->get(),
            'nextSortOrder' => MenuCategory::max('sort_order') + 1,
            'cuisineOptions' => $this->cuisineOptions(),
        ]);
    }

    /**
     * Filipino / Korean / Others, for Reports' Sales by Cuisine — the
     * restaurant's menu only; a POS's categories don't get the choice.
     */
    protected function cuisineOptions(): ?array
    {
        return CurrentDepartment::orRestaurant() === Department::Restaurant ? Cuisine::options() : null;
    }

    public function store(StoreMenuCategoryRequest $request): RedirectResponse
    {
        $data = array_filter($request->validated(), fn ($value, $key) => $key !== 'cuisine' || $value !== null, ARRAY_FILTER_USE_BOTH);
        $data['is_active'] = $request->boolean('is_active', true);

        MenuCategory::create($data);

        return redirect()->route('menu-categories.index')
            ->with('status', __('Menu category created successfully.'));
    }

    public function edit(MenuCategory $menuCategory): Response
    {
        return Inertia::render('MenuCategories/Edit', [
            'category' => $menuCategory,
            'existingCategories' => MenuCategory::where('id', '!=', $menuCategory->id)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            'cuisineOptions' => $this->cuisineOptions(),
        ]);
    }

    public function update(UpdateMenuCategoryRequest $request, MenuCategory $menuCategory): RedirectResponse
    {
        // No cuisine sent (a POS's category): it keeps the one it has.
        $data = array_filter($request->validated(), fn ($value, $key) => $key !== 'cuisine' || $value !== null, ARRAY_FILTER_USE_BOTH);
        $data['is_active'] = $request->boolean('is_active');

        $menuCategory->update($data);

        return redirect()->route('menu-categories.index')
            ->with('status', __('Menu category updated successfully.'));
    }

    public function toggleStatus(MenuCategory $menuCategory): RedirectResponse
    {
        $menuCategory->update(['is_active' => ! $menuCategory->is_active]);

        return redirect()->back()->with('status', $menuCategory->is_active
            ? __('":name" is now active.', ['name' => $menuCategory->name])
            : __('":name" is now inactive.', ['name' => $menuCategory->name]));
    }

    /**
     * Archives (soft-deletes) rather than permanently removing — reversible
     * via restore(), unlike the old hard delete.
     */
    public function destroy(MenuCategory $menuCategory): RedirectResponse
    {
        if ($menuCategory->menuItems()->exists()) {
            return redirect()->route('menu-categories.index')
                ->with('error', __('Cannot archive a category that still has menu items. Move or archive its items first.'));
        }

        $menuCategory->delete();

        return redirect()->route('menu-categories.index')
            ->with('status', __('":name" was archived.', ['name' => $menuCategory->name]));
    }

    public function restore(MenuCategory $menuCategory): RedirectResponse
    {
        $menuCategory->restore();

        return redirect()->route('menu-categories.index', ['archived' => 1])
            ->with('status', __('":name" was restored.', ['name' => $menuCategory->name]));
    }
}
