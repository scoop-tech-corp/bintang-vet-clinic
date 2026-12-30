<?php

namespace App\Http\Controllers;

use App\Exports\StockOpnameExport;
use App\Models\StockOpnameHistory;
use App\Models\StockOpnameProduct;
use App\Services\StockOpnameReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Cabang selalu dirujuk dengan branch_key "koneksi:id" karena id cabang tidak
 * unik antar database subdomain.
 */
class StockOpnameController extends Controller
{
    // Kasir terdaftar di sistem dengan role "resepsionis"
    const ROLES = ['admin', 'dokter', 'resepsionis'];

    const HISTORY_LIMIT = 200;

    // GET /api/stock-opname/cabang
    public function branches(Request $request)
    {
        $this->allowRoles($request, self::ROLES);

        [$branches, $unavailable] = $this->accessibleBranches($request);

        return response()->json([
            'branches'    => array_map(function ($b) {
                return ['key' => $b->key, 'branch_name' => $b->branch_name, 'source' => $b->source];
            }, $branches),
            'unavailable' => $unavailable,
        ]);
    }

    // GET /api/stock-opname
    public function index(Request $request)
    {
        $this->allowRoles($request, self::ROLES);
        $branch = $this->findBranch($request, $request->branch_key);

        $products = StockOpnameProduct::on($branch->connection)
            ->where('branch_id', $branch->id)
            ->where('isDeleted', 0)
            ->orderBy('id')
            ->get()
            ->map(function ($p) {
                return [
                    'id'           => $p->id,
                    'product_name' => $p->product_name,
                    'unit'         => $p->unit,
                    'quantity'     => $p->quantity,
                    'min_quantity' => $p->min_quantity,
                    'restock'      => StockOpnameProduct::restock($p->quantity, $p->min_quantity),
                    'note'         => $p->note,
                    'updated_by'   => $p->updated_by ?: $p->created_by,
                    'updated_at'   => $p->updated_at->format('d/m/Y H:i'),
                ];
            });

        return response()->json($products);
    }

    // POST /api/stock-opname — satu atau banyak produk ke satu atau banyak cabang
    public function create(Request $request)
    {
        $this->allowRoles($request, ['admin'], 'Hanya admin yang dapat menambahkan produk.');
        $this->check($request->all(), [
            'branch_keys'             => 'required|array|min:1',
            'branch_keys.*'           => 'required|string|distinct',
            'products'                => 'required|array|min:1|max:200',
            'products.*.product_name' => 'required|string|max:150',
            'products.*.unit'         => 'nullable|string|max:30',
            'products.*.quantity'     => 'nullable',
            'products.*.min_quantity' => 'nullable',
            'products.*.note'         => 'nullable|string|max:191',
        ]);

        // Semua input diperiksa dulu sebelum ada yang disimpan
        $branches = array_map(function ($key) use ($request) {
            return $this->findBranch($request, $key);
        }, array_values($request->branch_keys));

        $products = array_map(function ($p) {
            return [
                'product_name' => trim($p['product_name']),
                'unit'         => $this->cleanText($p['unit'] ?? null),
                'quantity'     => $this->parseQuantity($p['quantity'] ?? null, $p['product_name']),
                'min_quantity' => $this->parseQuantity($p['min_quantity'] ?? null, "Batas minimal {$p['product_name']}"),
                'note'         => $this->cleanText($p['note'] ?? null),
            ];
        }, array_values($request->products));

        $created = 0;
        $skipped = 0;
        $failed  = [];

        foreach ($branches as $branch) {
            try {
                $added = DB::connection($branch->connection)->transaction(function () use ($request, $branch, $products) {
                    return $this->insertProducts($request, $branch, $products);
                });
                $created += $added;
                $skipped += count($products) - $added;
            } catch (\Throwable $e) {
                Log::error('Stock opname: gagal menambah produk', ['branch' => $branch->key, 'error' => $e->getMessage()]);
                $failed[] = $branch->branch_name;
            }
        }

        $message = "{$created} produk berhasil ditambahkan.";
        if ($skipped) {
            $message .= " {$skipped} dilewati karena namanya sudah ada di cabang tersebut.";
        }
        if ($failed) {
            return $this->error($message . ' Gagal menyimpan di cabang: ' . implode(', ', $failed) . '. Silakan coba lagi.', 500);
        }

        return response()->json(['message' => $message, 'created' => $created, 'skipped' => $skipped]);
    }

    // PUT /api/stock-opname — ubah nama, satuan, dan batas minimal
    public function update(Request $request)
    {
        $this->allowRoles($request, ['admin'], 'Hanya admin yang dapat mengubah data produk.');
        $this->check($request->all(), [
            'id'           => 'required|integer',
            'product_name' => 'required|string|max:150',
            'unit'         => 'nullable|string|max:30',
        ]);

        $branch  = $this->findBranch($request, $request->branch_key);
        $product = $this->findProduct($branch, $request->id);
        $name    = trim($request->product_name);

        $duplicate = StockOpnameProduct::on($branch->connection)
            ->where('branch_id', $branch->id)
            ->where('isDeleted', 0)
            ->where('id', '!=', $product->id)
            ->whereRaw('LOWER(product_name) = ?', [Str::lower($name)])
            ->exists();
        if ($duplicate) {
            return $this->error("Produk \"{$name}\" sudah ada di cabang ini.");
        }

        $data = [
            'product_name' => $name,
            'unit'         => $this->cleanText($request->unit),
            'updated_by'   => $this->actorName($request, $branch),
        ];
        // Hanya dikirim bila diubah. Kosong berarti batasnya dihapus
        if ($request->exists('min_quantity')) {
            $data['min_quantity'] = $this->parseQuantity($request->min_quantity, 'Batas minimal');
        }
        $product->update($data);

        return response()->json(['message' => 'Produk berhasil diubah.']);
    }

    // PUT /api/stock-opname/jumlah — "tambah" menambah stok, "hitung" mengganti stok dengan hasil hitung
    public function updateQuantity(Request $request)
    {
        $this->allowRoles($request, self::ROLES);
        $this->check($request->all(), [
            'id'   => 'required|integer',
            'type' => 'required|in:' . StockOpnameHistory::TYPE_TAMBAH . ',' . StockOpnameHistory::TYPE_HITUNG,
            'note' => 'nullable|string|max:191',
        ]);

        $branch = $this->findBranch($request, $request->branch_key);
        $amount = $this->parseQuantity($request->quantity, 'Jumlah');
        $isAdd  = $request->type === StockOpnameHistory::TYPE_TAMBAH;

        if ($amount === null) {
            return $this->error('Jumlah wajib diisi.');
        }
        if ($isAdd && $amount <= 0) {
            return $this->error('Jumlah barang yang ditambah harus lebih dari 0.');
        }

        $product = DB::connection($branch->connection)->transaction(function () use ($request, $branch, $amount, $isAdd) {
            // Dikunci agar dua user yang menambah bersamaan tidak saling menimpa
            $product = $this->findProduct($branch, $request->id, true);
            $before  = $product->quantity;
            $after   = $isAdd ? round((float) $before + $amount, 3) : $amount;

            $product->update([
                'quantity'   => $after,
                'note'       => $this->cleanText($request->note),
                'updated_by' => $this->actorName($request, $branch),
            ]);
            $this->recordHistory($request, $branch, $product, $request->type, $before);

            return $product;
        });

        return response()->json(['message' => 'Jumlah berhasil disimpan.', 'quantity' => $product->quantity]);
    }

    // DELETE /api/stock-opname
    public function delete(Request $request)
    {
        $this->allowRoles($request, ['admin'], 'Hanya admin yang dapat menghapus produk.');
        $this->check($request->all(), ['id' => 'required|integer']);

        $branch = $this->findBranch($request, $request->branch_key);
        $this->findProduct($branch, $request->id)->update([
            'isDeleted'  => 1,
            'deleted_by' => $this->actorName($request, $branch),
            'deleted_at' => Carbon::now(),
        ]);

        return response()->json(['message' => 'Produk berhasil dihapus.']);
    }

    // GET /api/stock-opname/riwayat
    public function history(Request $request)
    {
        $this->allowRoles($request, self::ROLES);
        $this->check($request->all(), ['id' => 'required|integer']);

        $branch  = $this->findBranch($request, $request->branch_key);
        $product = $this->findProduct($branch, $request->id);
        $query   = StockOpnameHistory::on($branch->connection)->where('product_id', $product->id);

        return response()->json([
            'total' => (clone $query)->count(),
            'data'  => $query->orderByDesc('id')->limit(self::HISTORY_LIMIT)->get()->map(function ($h) {
                return [
                    'id'        => $h->id,
                    'date'      => $h->created_at->format('d/m/Y H:i'),
                    'type'      => StockOpnameHistory::TYPE_LABELS[$h->type],
                    'before'    => $h->quantity_before,
                    'change'    => $h->quantity_change,
                    'after'     => $h->quantity_after,
                    'note'      => $h->note,
                    'user_name' => $h->user_name,
                ];
            }),
        ]);
    }

    // GET /api/stock-opname/generate-excel?branch_key=...|all&month=YYYY-MM
    public function generateExcel(Request $request)
    {
        $this->allowRoles($request, self::ROLES);
        $this->check($request->all(), ['month' => 'required|date_format:Y-m']);

        $month = Carbon::createFromFormat('!Y-m', $request->month);
        if ($month->isFuture()) {
            return $this->error('Bulan yang dipilih belum berjalan.');
        }

        $all         = $request->branch_key === 'all';
        $unavailable = [];
        if ($all) {
            $this->allowRoles($request, ['admin'], 'Anda hanya dapat mengunduh data cabang sendiri.');
            [$branches, $unavailable] = $this->accessibleBranches($request);
        } else {
            $branches = [$this->findBranch($request, $request->branch_key)];
        }

        $reports = array_map(function ($branch) use ($month) {
            return ['branch' => $branch] + StockOpnameReport::build($branch, $month);
        }, $branches);

        $branchLabel = $all ? 'Semua Cabang' : preg_replace('/[^\w \-]/', '', Str::ascii($branches[0]->branch_name));
        $fileName    = "Stock Opname {$branchLabel} " . $month->locale('id')->translatedFormat('F Y') . '.xlsx';

        return Excel::download(new StockOpnameExport($reports, $month, $all, $unavailable), $fileName);
    }

    // ─── Akses & cabang ──────────────────────────────────────────────────────

    private function allowRoles(Request $request, array $roles, string $message = 'Anda tidak memiliki akses ke menu ini.'): void
    {
        if (!in_array($this->role($request), $roles, true)) {
            abort($this->error($message, 403));
        }
    }

    private function role(Request $request): string
    {
        return Str::lower($request->user()->role);
    }

    /**
     * Admin: semua cabang di database ini dan di subdomain lain yang terhubung.
     * Dokter dan kasir: cabangnya sendiri.
     *
     * @return array [daftar cabang, daftar subdomain yang tidak bisa diakses]
     */
    private function accessibleBranches(Request $request): array
    {
        $primary     = config('database.default');
        $isAdmin     = $this->role($request) === 'admin';
        $sources     = [$primary => $request->getHost()] + ($isAdmin ? config('stock_opname.remote_sources') : []);
        $branches    = [];
        $unavailable = [];

        foreach ($sources as $connection => $source) {
            try {
                // Kolom terbaru yang dicek, supaya subdomain yang belum di-migrate tidak ikut dipakai
                if ($connection !== $primary && !Schema::connection($connection)->hasColumn('stock_opname_products', 'min_quantity')) {
                    $unavailable[] = $source;
                    continue;
                }
                $rows = DB::connection($connection)->table('branches')
                    ->where('isDeleted', 0)
                    ->when(!$isAdmin, function ($q) use ($request) {
                        $q->where('id', $request->user()->branch_id);
                    })
                    ->orderBy('branch_name')
                    ->get(['id', 'branch_name']);
            } catch (\Throwable $e) {
                if ($connection === $primary) {
                    throw $e;
                }
                Log::error('Stock opname: sumber data tidak dapat diakses', ['source' => $source, 'error' => $e->getMessage()]);
                $unavailable[] = $source;
                continue;
            }

            foreach ($rows as $row) {
                $row->connection = $connection;
                $row->source     = $source;
                $row->key        = "{$connection}:{$row->id}";
                $branches[]      = $row;
            }
        }

        return [$branches, $unavailable];
    }

    private $branchCache;

    // Hanya mengembalikan cabang yang memang boleh diakses user
    private function findBranch(Request $request, $key): object
    {
        $this->branchCache = $this->branchCache ?? $this->accessibleBranches($request)[0];

        foreach ($this->branchCache as $branch) {
            if ($branch->key === $key) {
                return $branch;
            }
        }

        abort($this->error('Cabang tidak ditemukan atau Anda tidak memiliki akses ke cabang ini.', 403));
    }

    private function findProduct(object $branch, $id, bool $lock = false): StockOpnameProduct
    {
        $product = StockOpnameProduct::on($branch->connection)
            ->where('branch_id', $branch->id)
            ->where('isDeleted', 0)
            ->when($lock, function ($q) {
                $q->lockForUpdate();
            })
            ->find($id);

        if (!$product) {
            abort($this->error('Produk tidak ditemukan.', 404));
        }

        return $product;
    }

    // ─── Penyimpanan ─────────────────────────────────────────────────────────

    private function insertProducts(Request $request, object $branch, array $products): int
    {
        $existing = StockOpnameProduct::on($branch->connection)
            ->where('branch_id', $branch->id)
            ->where('isDeleted', 0)
            ->pluck('product_name')
            ->map(function ($name) {
                return Str::lower($name);
            })
            ->flip()
            ->all();

        $added = 0;
        foreach ($products as $data) {
            $key = Str::lower($data['product_name']);
            if (isset($existing[$key])) {
                continue;
            }
            $existing[$key] = true;

            $product = StockOpnameProduct::on($branch->connection)->create($data + [
                'branch_id'  => $branch->id,
                'created_by' => $this->actorName($request, $branch),
            ]);
            if ($data['quantity'] !== null) {
                $this->recordHistory($request, $branch, $product, StockOpnameHistory::TYPE_AWAL, null);
            }
            $added++;
        }

        return $added;
    }

    private function recordHistory(Request $request, object $branch, StockOpnameProduct $product, string $type, ?float $before): void
    {
        StockOpnameHistory::on($branch->connection)->create([
            'product_id'      => $product->id,
            'type'            => $type,
            'quantity_before' => $before,
            'quantity_change' => round($product->quantity - (float) $before, 3),
            'quantity_after'  => $product->quantity,
            'note'            => $product->note,
            'user_id'         => $this->isRemote($branch) ? null : $request->user()->id,
            'user_name'       => $this->actorName($request, $branch),
        ]);
    }

    private function isRemote(object $branch): bool
    {
        return $branch->connection !== config('database.default');
    }

    private function actorName(Request $request, object $branch): string
    {
        $user   = $request->user();
        $suffix = $this->isRemote($branch) ? " ({$request->getHost()})" : '';

        return Str::limit($user->fullname ?: $user->username, 100, '') . $suffix;
    }

    // ─── Input ───────────────────────────────────────────────────────────────

    private function check(array $data, array $rules): void
    {
        $validator = Validator::make($data, $rules, [
            'required'    => ':attribute wajib diisi.',
            'max'         => ':attribute terlalu panjang atau terlalu banyak (maksimal :max).',
            'date_format' => ':attribute tidak valid.',
        ], [
            'branch_keys'             => 'Cabang',
            'products'                => 'Produk',
            'products.*.product_name' => 'Nama produk',
            'products.*.unit'         => 'Satuan',
            'products.*.note'         => 'Keterangan',
            'product_name'            => 'Nama produk',
            'unit'                    => 'Satuan',
            'note'                    => 'Keterangan',
            'month'                   => 'Bulan',
        ]);

        if ($validator->fails()) {
            abort($this->error($validator->errors()->first()));
        }
    }

    private function cleanText($value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Menerima "38", "0,5", "0.5", "1/4", dan "1 1/2". Kosong berarti belum dihitung.
     * Angka seperti "1.000" ditolak karena bisa berarti 1 atau 1000.
     */
    private function parseQuantity($value, string $label): ?float
    {
        $value = is_scalar($value) || $value === null ? trim((string) $value) : 'x';

        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{1,7}([.,]\d{1,2})?$/', $value)) {
            return (float) str_replace(',', '.', $value);
        }
        if (preg_match('/^(?:(\d{1,7})\s+)?(\d{1,3})\/(\d{1,3})$/', $value, $m) && (int) $m[3] > 0) {
            return round((int) $m[1] + (int) $m[2] / (int) $m[3], 3);
        }

        abort($this->error("{$label}: \"{$value}\" bukan angka yang valid. Contoh yang benar: 38, 0,5, 1/4, atau 1 1/2."));
    }

    private function error(string $message, int $status = 422)
    {
        return response()->json(['message' => $message, 'errors' => [$message]], $status);
    }
}
