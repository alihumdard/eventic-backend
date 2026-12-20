<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Key/value platform settings managed by the super admin
 * (commission rate, payment provider keys, ...). Cached for speed.
 */
class Setting extends Model
{
    protected $fillable = ['key', 'value', 'is_encrypted'];

    protected function casts(): array
    {
        return ['is_encrypted' => 'boolean'];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = Cache::rememberForever('settings.all', fn () => static::all()->mapWithKeys(
            fn (self $s) => [$s->key => $s->is_encrypted && $s->value ? Crypt::decryptString($s->value) : $s->value]
        )->all());

        return $all[$key] ?? $default;
    }

    public static function put(string $key, mixed $value, bool $encrypted = false): void
    {
        static::updateOrCreate(
            ['key' => $key],
            ['value' => $encrypted && $value !== null ? Crypt::encryptString((string) $value) : $value, 'is_encrypted' => $encrypted],
        );
        Cache::forget('settings.all');
    }
}
