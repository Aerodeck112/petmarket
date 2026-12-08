<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** O modificare de pret in bloc (Catalog → Gestiune prețuri), cu preturile dinainte pentru anulare. */
class PriceChange extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['params' => 'array', 'reverted_at' => 'datetime'];

    public function items(): HasMany
    {
        return $this->hasMany(PriceChangeItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
