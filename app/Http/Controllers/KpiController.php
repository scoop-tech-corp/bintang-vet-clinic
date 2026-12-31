<?php

namespace App\Http\Controllers;

use App\Exports\KpiExport;
use App\Models\MedicineGroup;
use App\Services\DoctorKpi;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

/**
 * KPI dokter, khusus admin. Data digabung dari database ini dan dari subdomain
 * lain yang terhubung (config/stock_opname.php).
 */
class KpiController extends Controller
{
    // GET /api/kpi?month=YYYY-MM
    public function index(Request $request)
    {
        $this->allowAdmin($request);
        $month = $this->month($request);

        [$doctors, $unavailable] = $this->doctors($request, $month);
        [$names]                 = $this->groupNames($request, $month);

        return response()->json([
            'doctors'       => $doctors,
            'unavailable'   => $unavailable,
            'min_patients'  => DoctorKpi::MIN_PATIENTS,
            'labels'        => DoctorKpi::LABELS,
            // Kelompok tanpa kategori yang dipakai bulan ini membuat nilai lebih rendah dari seharusnya
            'uncategorized' => $names->where('category', null)->where('used', '>', 0)->count(),
        ]);
    }

    // GET /api/kpi/detail?month=YYYY-MM&key=koneksi:id_user
    public function detail(Request $request)
    {
        $this->allowAdmin($request);
        $month = $this->month($request);

        [$connection, $userId] = array_pad(explode(':', (string) $request->key, 2), 2, null);
        if (!isset($this->sources($request)[0][$connection]) || !ctype_digit((string) $userId)) {
            return $this->error('Dokter tidak ditemukan.', 404);
        }

        return response()->json(DoctorKpi::visits($connection, $month, (int) $userId)->reverse()->values()->map(function ($v) {
            return [
                'id'        => $v->id,
                'number'    => $v->number,
                'date'      => Carbon::parse($v->created_at)->format('d/m/Y H:i'),
                'complaint' => $v->complaint,
                'inpatient' => $v->inpatient,
                'type'      => $v->type,
                'scores'    => $v->scores,
                'services'  => $v->services->pluck('name'),
                'groups'    => $v->groups->map(function ($g) {
                    return ['name' => $g->name, 'category' => MedicineGroup::KPI_CATEGORIES[$g->category] ?? null];
                }),
            ];
        }));
    }

    // GET /api/kpi/kategori?month=YYYY-MM
    public function categories(Request $request)
    {
        $this->allowAdmin($request);
        [$names, $unavailable] = $this->groupNames($request, $this->month($request));

        return response()->json([
            'categories'  => MedicineGroup::KPI_CATEGORIES,
            'groups'      => $names,
            'unavailable' => $unavailable,
        ]);
    }

    // PUT /api/kpi/kategori — satu kategori untuk satu atau banyak nama, di semua cabang
    public function updateCategories(Request $request)
    {
        $this->allowAdmin($request);
        $validator = Validator::make($request->all(), [
            'names'    => 'required|array|min:1|max:500',
            'names.*'  => 'required|string|max:191',
            'category' => 'nullable|in:' . implode(',', array_keys(MedicineGroup::KPI_CATEGORIES)),
        ]);
        if ($validator->fails()) {
            return $this->error('Pilih minimal satu kelompok obat dan kategori yang tersedia.');
        }

        $failed = [];
        foreach ($this->sources($request)[0] as $connection => $source) {
            try {
                MedicineGroup::setKpiCategory($request->names, $request->category, $connection);
            } catch (\Throwable $e) {
                Log::error('KPI: gagal menyimpan kategori', ['source' => $source, 'error' => $e->getMessage()]);
                $failed[] = $source;
            }
        }
        if ($failed) {
            return $this->error('Kategori gagal disimpan di ' . implode(', ', $failed) . '. Silakan coba lagi.', 500);
        }

        return response()->json(['message' => 'Kategori ' . count($request->names) . ' kelompok obat berhasil disimpan.']);
    }

    // GET /api/kpi/generate-excel?month=YYYY-MM
    public function generateExcel(Request $request)
    {
        $this->allowAdmin($request);
        $month = $this->month($request);

        [$doctors, $unavailable] = $this->doctors($request, $month);
        $label = $month->copy()->locale('id')->translatedFormat('F Y');

        return Excel::download(new KpiExport($doctors, $label, $unavailable), "KPI Dokter {$label}.xlsx");
    }

    // ─── Data ────────────────────────────────────────────────────────────────

    /** @return array [dokter yang sudah diberi rank, subdomain yang tidak bisa diakses] */
    private function doctors(Request $request, Carbon $month): array
    {
        return $this->collect($request, function ($connection, $source) use ($month) {
            return DoctorKpi::summarize(DoctorKpi::visits($connection, $month), $connection, $source);
        }, function ($parts) {
            return DoctorKpi::rank($parts->flatten(1));
        });
    }

    /** @return array [nama kelompok obat dari semua database, subdomain yang tidak bisa diakses] */
    private function groupNames(Request $request, Carbon $month): array
    {
        return $this->collect($request, function ($connection) use ($month) {
            return DoctorKpi::groupNames($connection, $month);
        }, function ($parts) {
            $names = [];
            foreach ($parts as $part) {
                foreach ($part as $key => $row) {
                    $names[$key] = $names[$key] ?? ['name' => $row['name'], 'branches' => 0, 'used' => 0, 'categories' => []];
                    $names[$key]['branches']  += $row['branches'];
                    $names[$key]['used']      += $row['used'];
                    $names[$key]['categories'] = array_merge($names[$key]['categories'], $row['categories']);
                }
            }

            return collect($names)->map(function ($row) {
                // Kategori yang belum seragam antar cabang dianggap belum diisi, supaya admin memilih ulang
                $categories = array_values(array_unique($row['categories']));
                return [
                    'name'     => $row['name'],
                    'branches' => $row['branches'],
                    'used'     => $row['used'],
                    'category' => count($categories) === 1 ? $categories[0] : null,
                ];
            })->sort(function ($a, $b) {
                return [$b['used'], Str::lower($a['name'])] <=> [$a['used'], Str::lower($b['name'])];
            })->values();
        });
    }

    // Subdomain lain yang gagal diakses dilewati, database ini wajib berhasil
    private function collect(Request $request, callable $read, callable $merge): array
    {
        [$sources, $unavailable] = $this->sources($request);
        $parts = collect();

        foreach ($sources as $connection => $source) {
            try {
                $parts->push($read($connection, $source));
            } catch (\Throwable $e) {
                if ($connection === config('database.default')) {
                    throw $e;
                }
                Log::error('KPI: sumber data tidak dapat diakses', ['source' => $source, 'error' => $e->getMessage()]);
                $unavailable[] = $source;
            }
        }

        return [$merge($parts), $unavailable];
    }

    private $sourceCache;

    /** @return array [[koneksi => subdomain], subdomain yang belum siap] */
    private function sources(Request $request): array
    {
        if ($this->sourceCache) {
            return $this->sourceCache;
        }

        $sources     = [config('database.default') => $request->getHost()];
        $unavailable = [];
        foreach (config('stock_opname.remote_sources') as $connection => $source) {
            try {
                $isReady = Schema::connection($connection)->hasColumn('medicine_groups', 'kpi_category');
            } catch (\Throwable $e) {
                Log::error('KPI: sumber data tidak dapat diakses', ['source' => $source, 'error' => $e->getMessage()]);
                $isReady = false;
            }
            if ($isReady) {
                $sources[$connection] = $source;
            } else {
                $unavailable[] = $source;
            }
        }

        return $this->sourceCache = [$sources, $unavailable];
    }

    // ─── Akses & input ───────────────────────────────────────────────────────

    private function allowAdmin(Request $request): void
    {
        if (Str::lower($request->user()->role) !== 'admin') {
            abort($this->error('Menu KPI hanya untuk admin.', 403));
        }
    }

    private function month(Request $request): Carbon
    {
        if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', (string) $request->month)) {
            abort($this->error('Bulan tidak valid.'));
        }
        $month = Carbon::createFromFormat('!Y-m', $request->month);
        if ($month->isFuture()) {
            abort($this->error('Bulan yang dipilih belum berjalan.'));
        }

        return $month;
    }

    private function error(string $message, int $status = 422)
    {
        return response()->json(['message' => $message, 'errors' => [$message]], $status);
    }
}
