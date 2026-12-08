<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonthlyReport extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'month' => 'date',
            'data' => 'array',
            'show_time' => 'boolean',
            'shared_at' => 'datetime',
        ];
    }

    public function sharedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shared_by_id')->withTrashed();
    }
}
