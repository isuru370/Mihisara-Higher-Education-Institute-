<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Key / value settings of the institute.
 */
class AppSetting extends Model
{
    protected $fillable = ['key', 'value'];

    private static array $cache = [];

    public static function get(string $key, $default = null)
    {
        if (!array_key_exists($key, self::$cache)) {
            try {
                self::$cache[$key] = static::query()->where('key', $key)->value('value');
            } catch (\Throwable $e) {
                // table not migrated yet: use the default
                self::$cache[$key] = null;
            }
        }

        return self::$cache[$key] ?? $default;
    }

    public static function put(string $key, $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        self::$cache[$key] = $value;
    }

    public static function flushCache(): void
    {
        self::$cache = [];
    }
}
