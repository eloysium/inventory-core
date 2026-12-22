<?php

namespace Eloysium\Inventory\Exceptions;

class InvalidLocation extends InventoryException
{
    public function errorCode(): string
    {
        return 'invalid_location';
    }

    public static function codeInvalid(string $code): self
    {
        return self::make("Location code [{$code}] may not be empty, longer than 64 characters, or contain \"/\".", ["code" => $code]);
    }

    public static function duplicateCode(string $fullCode): self
    {
        return self::make("A location with code [{$fullCode}] already exists.", ["full_code" => $fullCode]);
    }

    public static function cycle(): self
    {
        return self::make("A location cannot be moved under itself or one of its descendants.");
    }

    public static function systemLocation(string $fullCode): self
    {
        return self::make("System location [{$fullCode}] cannot be changed or archived.", ["full_code" => $fullCode]);
    }

    public static function hasActiveChildren(string $fullCode): self
    {
        return self::make("Location [{$fullCode}] still has active child locations.", ["full_code" => $fullCode]);
    }

    public static function virtualParent(): self
    {
        return self::make("Physical locations cannot be placed under a virtual location.");
    }

    public static function typeUsageMismatch(string $type, string $usage): self
    {
        return self::make("Location type [{$type}] does not match usage [{$usage}]: virtual types need a non-internal usage and vice versa.", ["type" => $type, "usage" => $usage]);
    }

    public static function pathTooLong(string $fullCode, int $max): self
    {
        return self::make("Location path [{$fullCode}] is longer than {$max} characters.", ["full_code" => $fullCode, "max" => $max]);
    }

    public static function inactiveParent(string $fullCode): self
    {
        return self::make("Location [{$fullCode}] is archived and cannot have child locations.", ["full_code" => $fullCode]);
    }

    public static function hasStock(string $fullCode): self
    {
        return self::make("Location [{$fullCode}] still holds stock and cannot be archived.", ["full_code" => $fullCode]);
    }

    public static function systemMissing(string $usage): self
    {
        return self::make("System location for usage [{$usage}] is missing. Run inventory:install.", ["usage" => $usage]);
    }

    public static function notInSubtree(string $fullCode, string $root): self
    {
        return self::make("Location [{$fullCode}] is not [{$root}] or below it.", ['location' => $fullCode, 'root' => $root]);
    }

    public static function unknown(string $ref): self
    {
        return self::make("No location matches [{$ref}].", ['location' => $ref]);
    }
}
