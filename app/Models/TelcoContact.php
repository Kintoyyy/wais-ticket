<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TelcoContact extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];
}
