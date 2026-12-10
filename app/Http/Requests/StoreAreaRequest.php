<?php

namespace App\Http\Requests;

use App\Support\CurrentDepartment;
use Illuminate\Foundation\Http\FormRequest;

class StoreAreaRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:100', CurrentDepartment::unique('areas', 'name')],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
