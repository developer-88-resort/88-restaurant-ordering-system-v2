<?php

namespace App\Concerns;

use App\Enums\Department;
use App\Support\CurrentDepartment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A row owned by one POS (see App\Enums\Department). Every query on the
 * model only sees the current department's rows (App\Support\
 * CurrentDepartment) — lists, counts, route-model binding and validation
 * through Eloquent alike — so the restaurant, Massage and Minibar can share
 * the same ordering code without ever seeing each other's menu, spaces or
 * orders. With no current department (console, Reports) every row shows.
 *
 * A new row takes its parent's department (see departmentParent()), else
 * the current one.
 */
trait BelongsToDepartment
{
    public static function bootBelongsToDepartment(): void
    {
        static::addGlobalScope('department', function (Builder $query) {
            $departments = CurrentDepartment::scopedValues();

            if ($departments !== null) {
                $query->whereIn($query->qualifyColumn('department'), $departments);
            }
        });

        static::creating(function (Model $model) {
            if ($model->getAttribute('department')) {
                return;
            }

            $parent = $model->departmentParent();

            $model->setAttribute('department', $parent?->getAttribute('department') ?? CurrentDepartment::orRestaurant());
        });
    }

    public function initializeBelongsToDepartment(): void
    {
        $this->mergeCasts(['department' => Department::class]);
        // Set by code (a migration, a seeder, a POS's own record), never by
        // a form: no request validates a department field.
        $this->mergeFillable(['department']);
    }

    /**
     * The row this one belongs under (a menu item's category, a space's
     * area), whose department it takes when created. Read without the
     * scope, so a row created outside any department still inherits.
     */
    protected function departmentParent(): ?Model
    {
        return null;
    }

    public function scopeInDepartment(Builder $query, Department $department): Builder
    {
        return $query->withoutGlobalScope('department')
            ->where($query->qualifyColumn('department'), $department->value);
    }
}
