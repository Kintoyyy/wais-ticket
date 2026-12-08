<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ToolConnection extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    /** Config backups of routers. */
    public const OXIDIZED = 'oxidized';

    /** Virtual machines and their backups. */
    public const PROXMOX = 'proxmox';

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'allow_insecure' => 'boolean',
            'is_enabled' => 'boolean',
        ];
    }
}
