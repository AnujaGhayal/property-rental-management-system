<?php

namespace App\Enums\Concerns;

use Illuminate\Support\Str;

/** Shared helpers for string-backed enums used in forms, tables and badges. */
trait EnumHelpers
{
    public function getLabel(): string
    {
        return method_exists($this, 'labels') ? ($this->labels()[$this->value] ?? Str::headline($this->value)) : Str::headline($this->value);
    }

    public function label(): string
    {
        return $this->getLabel();
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn ($c) => [$c->value => $c->getLabel()])->all();
    }

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }

    public function getColor(): string|array|null
    {
        return method_exists($this, 'colors') ? ($this->colors()[$this->value] ?? 'gray') : 'gray';
    }
}
