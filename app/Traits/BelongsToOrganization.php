<?php

namespace App\Traits;

use App\Models\Organization\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToOrganization
{
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function scopeForOrganization(Builder $query, string $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    protected static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', function (Builder $builder) {
            if (! auth()->check()) {
                return;
            }

            // Fail closed: a signed-in user without an organization sees no tenant rows
            $organizationId = auth()->user()->organization_id;

            if ($organizationId) {
                $builder->where($builder->getModel()->qualifyColumn('organization_id'), $organizationId);
            } else {
                $builder->whereRaw('1 = 0');
            }
        });
    }
}
