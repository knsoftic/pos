<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An operator secret, encrypted at rest with the app key.
 *
 * ⚠️ Not a platform setting. Those are overlaid onto config on every request
 * — fine for a brand name, wrong for a token that can write to the
 * operator's Google Drive. Read through {@see self::value()} by the one
 * service that needs it, at the moment it needs it, and never rendered back
 * into a form.
 *
 * If the app key changes, these can no longer be read: `value()` answers
 * null rather than throwing, and the screen asks for them again. That is the
 * right failure — a secret that silently decrypted to garbage would be worse.
 */
class SecureSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }

    public static function value(string $key): ?string
    {
        try {
            $value = static::query()->where('key', $key)->first()?->value;
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return null;
        }

        return $value === null || $value === '' ? null : (string) $value;
    }

    public static function put(string $key, ?string $value, ?int $adminId = null): void
    {
        if ($value === null || $value === '') {
            static::query()->where('key', $key)->delete();

            return;
        }

        static::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $adminId]);
    }
}
