<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A line of a person's own shopping list (More → Shopping list). Private: only its owner sees it, the company Owner
 * included. Separate from Parts and jobs.
 *
 * @property int $id
 * @property int $company_id
 * @property int $user_id
 * @property string $title
 * @property string|null $quantity
 * @property string|null $store
 * @property Carbon|null $bought_at
 */
class ShoppingListItem extends Model
{
    use BelongsToCompany;

    protected $fillable = ['title', 'quantity', 'store'];

    protected function casts(): array
    {
        return ['bought_at' => 'datetime'];
    }

    /**
     * @param  Builder<ShoppingListItem>  $query
     */
    public function scopeOwnedBy(Builder $query, User $user): void
    {
        $query->where('user_id', $user->id);
    }
}
