<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddMinQuantityToStockOpnameProductsTable extends Migration
{
    public function up()
    {
        Schema::table('stock_opname_products', function (Blueprint $table) {
            // null = tidak ada batas minimal
            $table->decimal('min_quantity', 12, 3)->nullable()->after('quantity');
        });
    }

    public function down()
    {
        Schema::table('stock_opname_products', function (Blueprint $table) {
            $table->dropColumn('min_quantity');
        });
    }
}
