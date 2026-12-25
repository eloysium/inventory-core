<?php

namespace Eloysium\Inventory;

use Eloysium\Inventory\Exceptions\InvalidConfiguration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class Inventory
{
    /**
     * Resolve the configured model class for a key such as "product".
     * Overrides must extend $base, so package code can rely on its API.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $base
     * @return class-string<TModel>
     */
    public static function model(string $key, string $base): string
    {
        $class = config("inventory.models.{$key}");

        if (! is_string($class) || ! is_a($class, $base, true)) {
            throw InvalidConfiguration::unknownModel($key);
        }

        return $class;
    }

    /**
     * Prefixed table name, e.g. "products" -> "inv_products".
     */
    public static function table(string $name): string
    {
        return (string) config('inventory.table_prefix', '').$name;
    }

    /**
     * The name of an index that a query names in a hint: given to the
     * migration too, so both agree. It has the connection's prefix, because
     * index names are unique per schema on Postgres. Laravel accepts no
     * dashes or dots in a hint.
     */
    public static function index(string $table, string $suffix): string
    {
        return str_replace(['-', '.'], '_', DB::connection()->getTablePrefix().self::table($table)).'_'.$suffix;
    }

    public static function feature(string $name): bool
    {
        return (bool) config("inventory.features.{$name}", false);
    }
}
