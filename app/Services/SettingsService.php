<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;

class SettingsService
{
    private array $memo = [];

    public function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->memo)) return $this->memo[$key];
        $row = Setting::where('key', $key)->first();
        $value = $row ? ($row->value['v'] ?? null) : null;
        return $this->memo[$key] = $value ?? $default ?? config("prms.defaults.$key");
    }

    public function set(string $key, mixed $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => ['v' => $value]]);
        $this->memo[$key] = $value;
    }

    public function int(string $key): int { return (int) $this->get($key); }

    /** @return int[] */
    public function intList(string $key): array
    {
        return collect(explode(',', (string) $this->get($key)))->map(fn ($v) => (int) trim($v))->filter()->unique()->sortDesc()->values()->all();
    }

    public function currency(): string { return (string) $this->get('currency', 'AED'); }

    public function forget(): void { $this->memo = []; }
}
