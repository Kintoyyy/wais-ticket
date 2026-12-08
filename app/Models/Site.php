<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Site extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }
}
