<?php

namespace App\Http\Controllers;

use App\Enums\Department;
use App\Support\CurrentDepartment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Superadmin's Massage / Minibar switch on the second POS. Staff and
 * Admins never get it: they always work in their own department.
 */
class PosDepartmentController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        abort_unless(CurrentDepartment::isPosHost($request), 404);

        $data = $request->validate([
            'department' => ['required', Rule::in(array_map(fn (Department $department) => $department->value, Department::posCases()))],
        ]);

        $request->session()->put(CurrentDepartment::SESSION_KEY, $data['department']);

        // Back to the same section's list: a page for one record (an order,
        // a menu item) belongs to the department just left.
        CurrentDepartment::set(Department::from($data['department']));

        return redirect()->route($request->user()->homeRouteName())
            ->with('status', __('Now working in the :department POS.', ['department' => Department::from($data['department'])->label()]));
    }
}
