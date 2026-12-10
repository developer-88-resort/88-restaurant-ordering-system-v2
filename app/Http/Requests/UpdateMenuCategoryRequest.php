<?php

namespace App\Http\Requests;

use App\Enums\Cuisine;
use App\Support\CurrentDepartment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMenuCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', CurrentDepartment::unique('menu_categories', 'name')->ignore($this->route('menu_category'))],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'cuisine' => ['nullable', Rule::enum(Cuisine::class)],
        ];
    }
}
