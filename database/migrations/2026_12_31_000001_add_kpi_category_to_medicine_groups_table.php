<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddKpiCategoryToMedicineGroupsTable extends Migration
{
    public function up()
    {
        Schema::table('medicine_groups', function (Blueprint $table) {
            // Lihat MedicineGroup::KPI_CATEGORIES. null = belum diisi
            $table->string('kpi_category', 20)->nullable()->after('group_name');
        });
    }

    public function down()
    {
        Schema::table('medicine_groups', function (Blueprint $table) {
            $table->dropColumn('kpi_category');
        });
    }
}
