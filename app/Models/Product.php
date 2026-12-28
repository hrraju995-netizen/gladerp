<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Catalog identity only; no stored stock balance, cost or permission grants. */
class Product extends Model
{
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['id' => 'string', 'version' => 'integer', 'is_active' => 'boolean', 'category_id' => 'string', 'brand_id' => 'string'];
    }

    /** Apply only to a current row locked by the caller; this method does not save. */
    public function renameForVersion(string $name, int $expectedVersion): bool
    {
        return $this->editDetailsForVersion($name, $this->category_id, $this->brand_id, $expectedVersion);
    }

    /** Caller must authorize and lock any newly selected classification rows before saving. */
    public function editDetailsForVersion(string $name, ?string $categoryId, ?string $brandId, int $expectedVersion): bool
    {
        if (! $this->exists || $this->is_active !== true || $expectedVersion < 1 || $this->version !== $expectedVersion) {
            return false;
        }
        foreach ([$categoryId, $brandId] as $identity) {
            if ($identity !== null && (! preg_match('/\A[1-9][0-9]{0,18}\z/', $identity)
                || (strlen($identity) === 19 && strcmp($identity, '9223372036854775807') > 0))) {
                return false;
            }
        }
        if ($this->name === $name && $this->category_id === $categoryId && $this->brand_id === $brandId) {
            return true;
        }
        if ($this->version >= 2147483647) {
            return false;
        }

        $this->name = $name;
        $this->category_id = $categoryId;
        $this->brand_id = $brandId;
        $this->version++;

        return true;
    }

    /** Current locked snapshot only; never deletes or releases the code. */
    public function deactivateForVersion(int $expectedVersion): bool
    {
        if (! $this->exists || $expectedVersion < 1 || $this->version !== $expectedVersion
            || ! is_bool($this->is_active)) {
            return false;
        }
        if ($this->is_active === false) {
            return true;
        }
        if ($this->version >= 2147483647) {
            return false;
        }
        $this->is_active = false;
        $this->version++;

        return true;
    }
}
