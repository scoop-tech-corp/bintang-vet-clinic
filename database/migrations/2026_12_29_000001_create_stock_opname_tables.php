<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateStockOpnameTables extends Migration
{
    public function up()
    {
        Schema::create('stock_opname_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('product_name', 150);
            $table->string('unit', 30)->nullable();
            // null = belum pernah dihitung
            $table->decimal('quantity', 12, 3)->nullable();
            $table->string('note', 191)->nullable();
            $table->string('created_by', 150);
            $table->string('updated_by', 150)->nullable();
            $table->boolean('isDeleted')->default(false);
            $table->string('deleted_by', 150)->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'isDeleted']);
        });

        Schema::create('stock_opname_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            // awal = stok saat produk dibuat, tambah = barang masuk, hitung = hasil hitung ulang
            $table->string('type', 10);
            $table->decimal('quantity_before', 12, 3)->nullable();
            $table->decimal('quantity_change', 12, 3);
            $table->decimal('quantity_after', 12, 3);
            $table->string('note', 191)->nullable();
            // Kosong bila diubah admin dari subdomain lain, karena id user berbeda di tiap database
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 150);
            $table->timestamps();

            $table->index(['product_id', 'created_at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('stock_opname_histories');
        Schema::dropIfExists('stock_opname_products');
    }
}
