<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TABLES = [
        'inventory_categories',
        'inventory_suppliers',
        'inventory_products',
        'inventory_borrowings',
        'inventory_amendments',
        'inventory_product_histories',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'school_id')) {
                continue;
            }

            Schema::table($tableName, static function (Blueprint $table): void {
                $table->unsignedBigInteger('school_id')->nullable()->index()->after('id');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'school_id')) {
                continue;
            }

            Schema::table($tableName, static function (Blueprint $table): void {
                $table->dropIndex(['school_id']);
                $table->dropColumn('school_id');
            });
        }
    }
};
