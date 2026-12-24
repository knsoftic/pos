<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One off-site backup run — what it sent, and what it could not (#backups). */
class BackupRun extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_OK = 'ok';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'trigger', 'status', 'started_at', 'finished_at', 'full_file',
        'shops_total', 'shops_uploaded', 'bytes_uploaded', 'pruned',
        'failures', 'message', 'admin_id',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'failures' => 'array',
        ];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }

    public function badgeClass(): string
    {
        return match ($this->status) {
            self::STATUS_OK => 'badge-green',
            self::STATUS_PARTIAL => 'badge-amber',
            self::STATUS_FAILED => 'badge-red',
            default => 'badge-slate',
        };
    }

    public function label(): string
    {
        return match ($this->status) {
            self::STATUS_OK => 'All sent',
            self::STATUS_PARTIAL => 'Partly sent',
            self::STATUS_FAILED => 'Failed',
            default => 'Running',
        };
    }
}
