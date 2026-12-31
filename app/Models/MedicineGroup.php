<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MedicineGroup extends Model
{
    // Menentukan kelompok obat ini menambah nilai KPI dokter yang mana
    const KPI_CATEGORIES = [
        'oral_suntik'   => 'Oral/Suntik',
        'suportif'      => 'Suportif',
        'penunjang'     => 'Penunjang',
        'preventif'     => 'Preventif',
        'operasi'       => 'Operasi',
        'tidak_dinilai' => 'Tidak dinilai',
    ];

    protected $table = "medicine_groups";

    protected $dates = ['deleted_at'];

    protected $guarded = ['id'];

    protected $fillable = ['group_name',
        'kpi_category',
        'branch_id',
        'user_id'];

    protected static function booted()
    {
        // Kelompok baru mengikuti kategori kelompok bernama sama di cabang lain
        static::creating(function ($group) {
            if (!$group->kpi_category) {
                $group->kpi_category = static::query()
                    ->where('isDeleted', 0)
                    ->whereNotNull('kpi_category')
                    ->whereRaw('LOWER(TRIM(group_name)) = ?', [self::nameKey($group->group_name)])
                    ->value('kpi_category');
            }
        });
    }

    public static function nameKey(string $name): string
    {
        return Str::lower(trim($name));
    }

    // Kategori berlaku per nama, jadi semua cabang di database tersebut ikut berubah
    public static function setKpiCategory(array $names, ?string $category, ?string $connection = null): int
    {
        $keys = array_values(array_unique(array_map([self::class, 'nameKey'], $names)));

        return DB::connection($connection)->table('medicine_groups')
            ->where('isDeleted', 0)
            ->whereIn(DB::raw('LOWER(TRIM(group_name))'), $keys)
            ->update(['kpi_category' => $category]);
    }
}
