<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelcoContact extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'added_by_company' => 'boolean',
            'delete_asked_at' => 'datetime',
        ];
    }

    public function deleteAskedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delete_asked_by_id')->withTrashed();
    }
}
