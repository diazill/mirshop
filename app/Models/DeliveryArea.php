<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Area antar pesanan online beserta ongkirnya. Pesanan menyalin nama dan ongkir saat checkout. */
class DeliveryArea extends Model
{
    use Auditable;

    protected $fillable = ['name', 'description', 'fee', 'is_active', 'sort_order'];

    protected $casts = ['fee' => 'integer', 'is_active' => 'boolean', 'sort_order' => 'integer'];

    protected $attributes = ['is_active' => true, 'sort_order' => 0];

    public function auditedFields(): array
    {
        return ['name', 'fee', 'is_active'];
    }

    public function auditLabel(): string
    {
        return (string) $this->name;
    }

    public function scopeActiveOrdered(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('name');
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'description' => $this->description, 'fee' => $this->fee];
    }
}
