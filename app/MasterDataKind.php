<?php

namespace App;

/** Fixed identifiers only; request values never become arbitrary SQL table names. */
enum MasterDataKind: string
{
    case Warehouses = 'warehouses';
    case Customers = 'customers';
    case Suppliers = 'suppliers';
    case Categories = 'categories';
    case Brands = 'brands';

    public function hasContacts(): bool
    {
        return ! in_array($this, [self::Categories, self::Brands], true);
    }

    public function permission(string $action): string
    {
        return 'catalog.'.$this->value.'.'.$action;
    }
}
