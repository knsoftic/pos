<?php

use App\Models\Business;
use App\Services\CatalogService;
use Illuminate\Database\Migrations\Migration;

/*
 | Shops opened before 2026-12-29 started with a single unit, "Piece". The POS
 | is sold to chemists, jewellers and cloth shops as much as to grocers, so
 | every shop now gets the everyday units (Kilogram, Litre, Meter, Strip,
 | Tola…). Only the ones a shop does not already have — by name or short name —
 | are added; nothing a shop made itself is renamed or duplicated.
 */
return new class extends Migration
{
    public function up(): void
    {
        $catalog = app(CatalogService::class);

        Business::withTrashed()->orderBy('id')->each(function (Business $business) use ($catalog): void {
            $catalog->ensureStandardUnits($business);
        });
    }

    public function down(): void
    {
        // Units may already be on products; taking them away would orphan them.
    }
};
