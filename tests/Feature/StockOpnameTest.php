<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JWTAuth;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Memakai SQLite di memori untuk meniru dua subdomain: "mysql" (subdomain ini)
 * dan "mysql_third" (subdomain lain). Id cabang sengaja dibuat sama.
 */
class StockOpnameTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        config([
            'database.default'                 => 'mysql',
            'database.connections.mysql'       => $sqlite,
            'database.connections.mysql_third' => $sqlite,
            'stock_opname.remote_sources'      => ['mysql_third' => 'hellovet.stellavet.net'],
            'jwt.secret'                       => str_repeat('s', 40),
        ]);

        foreach (['mysql', 'mysql_third'] as $connection) {
            DB::purge($connection);
            Schema::connection($connection)->create('branches', function (Blueprint $table) {
                $table->id();
                $table->string('branch_name');
                $table->boolean('isDeleted')->default(false);
            });
        }
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('fullname');
            $table->string('role');
            $table->integer('branch_id');
            $table->boolean('isDeleted')->default(false);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        $this->migrateOn('mysql');
        $this->migrateOn('mysql_third');

        DB::table('branches')->insert([
            ['id' => 1, 'branch_name' => 'Bintaro', 'isDeleted' => 0],
            ['id' => 2, 'branch_name' => 'Radio Dalam', 'isDeleted' => 0],
            ['id' => 3, 'branch_name' => 'Tutup', 'isDeleted' => 1],
        ]);
        DB::connection('mysql_third')->table('branches')->insert([
            ['id' => 1, 'branch_name' => 'Pasar Rebo', 'isDeleted' => 0],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function migrateOn(string $connection): void
    {
        require_once database_path('migrations/2026_12_29_000001_create_stock_opname_tables.php');
        require_once database_path('migrations/2026_12_30_000001_add_min_quantity_to_stock_opname_products_table.php');
        DB::setDefaultConnection($connection);
        (new \CreateStockOpnameTables())->up();
        (new \AddMinQuantityToStockOpnameProductsTable())->up();
        DB::setDefaultConnection('mysql');
    }

    private function as(string $role, int $branchId = 1): self
    {
        $user = User::firstOrCreate(
            ['username' => "{$role}{$branchId}"],
            ['fullname' => ucfirst($role), 'role' => $role, 'branch_id' => $branchId]
        );

        return $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($user), 'Accept' => 'application/json']);
    }

    private function addProduct(array $product, array $keys = ['mysql:1']): void
    {
        $this->as('admin')->postJson('/api/stock-opname', ['branch_keys' => $keys, 'products' => [$product]])->assertOk();
    }

    private function setQuantity(string $role, string $type, $quantity, string $key = 'mysql:1', int $id = 1, $note = null)
    {
        return $this->as($role)->putJson('/api/stock-opname/jumlah', [
            'branch_key' => $key, 'id' => $id, 'type' => $type, 'quantity' => $quantity, 'note' => $note,
        ]);
    }

    private function sheets(string $url, string $role = 'admin'): array
    {
        $response = $this->as($role)->get($url)->assertOk();
        $file     = $response->baseResponse->getFile()->getPathname();
        $book     = IOFactory::load($file);
        unlink($file);
        $result   = [];
        foreach ($book->getAllSheets() as $sheet) {
            $result[$sheet->getTitle()] = $sheet->toArray(null, false, false);
        }

        return $result;
    }

    public function testOnlyAdminDokterAndKasirHaveAccess()
    {
        foreach (['admin', 'dokter', 'resepsionis'] as $role) {
            $this->as($role)->getJson('/api/stock-opname?branch_key=mysql:1')->assertOk();
        }
        foreach (['paramedis', 'admin_gudang'] as $role) {
            $this->as($role)->getJson('/api/stock-opname?branch_key=mysql:1')->assertStatus(403);
        }
        $this->flushHeaders()->getJson('/api/stock-opname')->assertStatus(401);
    }

    public function testOnlyAdminManagesProducts()
    {
        $this->addProduct(['product_name' => 'F4', 'quantity' => '12']);

        foreach (['dokter', 'resepsionis'] as $role) {
            $this->as($role)->postJson('/api/stock-opname', ['branch_keys' => ['mysql:1'], 'products' => [['product_name' => 'X']]])->assertStatus(403);
            $this->as($role)->putJson('/api/stock-opname', ['branch_key' => 'mysql:1', 'id' => 1, 'product_name' => 'X'])->assertStatus(403);
            $this->as($role)->deleteJson('/api/stock-opname', ['branch_key' => 'mysql:1', 'id' => 1])->assertStatus(403);
        }

        $this->as('admin')->putJson('/api/stock-opname', ['branch_key' => 'mysql:1', 'id' => 1, 'product_name' => 'F4 baru', 'unit' => 'box'])->assertOk();
        $this->assertSame('F4 baru', DB::table('stock_opname_products')->value('product_name'));
        $this->as('admin')->deleteJson('/api/stock-opname', ['branch_key' => 'mysql:1', 'id' => 1])->assertOk();
        $this->as('admin')->getJson('/api/stock-opname?branch_key=mysql:1')->assertExactJson([]);
    }

    public function testEveryRoleChangesQuantityAndHistoryRecordsWho()
    {
        $this->addProduct(['product_name' => 'F3/Tricat', 'quantity' => '10']);
        $this->setQuantity('dokter', 'tambah', '5')->assertOk()->assertJson(['quantity' => 15]);
        $this->setQuantity('resepsionis', 'hitung', '1/4', 'mysql:1', 1, 'exp')->assertOk()->assertJson(['quantity' => 0.25]);

        $history = $this->as('dokter')->getJson('/api/stock-opname/riwayat?branch_key=mysql:1&id=1')->assertOk()->json();
        $this->assertSame(3, $history['total']);
        $this->assertEquals(
            [['Resepsionis', 'Hitung ulang', -14.75, 0.25, 'exp'], ['Dokter', 'Tambah barang', 5, 15, null], ['Admin', 'Stok awal', 10, 10, null]],
            array_map(function ($h) {
                return [$h['user_name'], $h['type'], $h['change'], $h['after'], $h['note']];
            }, $history['data'])
        );
    }

    public function testQuantityFormats()
    {
        $this->addProduct(['product_name' => 'Xyla']);
        $this->assertNull(DB::table('stock_opname_products')->value('quantity'));

        foreach (['38' => 38, '0,5' => 0.5, '0.5' => 0.5, '1/2' => 0.5, '1 1/2' => 1.5, '0' => 0] as $input => $expected) {
            $this->setQuantity('dokter', 'hitung', (string) $input)->assertOk()->assertJson(['quantity' => $expected]);
        }
        foreach (['', '-', '-1', '1.000', 'abc', '1/0', ['x']] as $input) {
            $this->setQuantity('dokter', 'hitung', $input)->assertStatus(422);
        }
        $this->setQuantity('dokter', 'tambah', '0')->assertStatus(422);
    }

    public function testNonAdminIsLimitedToOwnBranch()
    {
        $this->addProduct(['product_name' => 'F4', 'quantity' => '1'], ['mysql:1', 'mysql:2', 'mysql_third:1']);

        $this->as('dokter')->getJson('/api/stock-opname/cabang')->assertOk()->assertJsonCount(1, 'branches')->assertJsonPath('branches.0.key', 'mysql:1');

        foreach (['mysql:2', 'mysql_third:1', 'mysql:3', '', 'all'] as $key) {
            $this->as('dokter')->getJson("/api/stock-opname?branch_key={$key}")->assertStatus(403);
            $this->as('dokter')->getJson("/api/stock-opname/riwayat?id=1&branch_key={$key}")->assertStatus(403);
            $this->as('dokter')->getJson("/api/stock-opname/generate-excel?month=2026-01&branch_key={$key}")->assertStatus(403);
            $this->setQuantity('dokter', 'hitung', '9', $key)->assertStatus(403);
        }
        // Produk cabang lain tidak bisa diubah lewat branch_key cabang sendiri
        $this->setQuantity('dokter', 'hitung', '9', 'mysql:1', 2)->assertStatus(404);
    }

    public function testAdminReachesOtherSubdomainsWithoutMixingBranchIds()
    {
        $this->as('admin')->getJson('/api/stock-opname/cabang')->assertOk()
            ->assertJsonPath('unavailable', [])
            ->assertJsonPath('branches.*.key', ['mysql:1', 'mysql:2', 'mysql_third:1']);

        $this->addProduct(['product_name' => 'Kateter', 'quantity' => '14'], ['mysql_third:1']);

        $this->as('admin')->getJson('/api/stock-opname?branch_key=mysql:1')->assertExactJson([]);
        $this->as('admin')->getJson('/api/stock-opname?branch_key=mysql_third:1')->assertJsonPath('0.quantity', 14);

        $history = DB::connection('mysql_third')->table('stock_opname_histories')->first();
        $this->assertNull($history->user_id);
        $this->assertSame('Admin (localhost)', $history->user_name);
    }

    public function testUnreachableSubdomainIsReported()
    {
        Schema::connection('mysql_third')->drop('stock_opname_products');

        $this->as('admin')->getJson('/api/stock-opname/cabang')->assertOk()
            ->assertJsonPath('unavailable', ['hellovet.stellavet.net'])
            ->assertJsonCount(2, 'branches');

        $sheets = $this->sheets('/api/stock-opname/generate-excel?branch_key=all&month=' . date('Y-m'));
        $this->assertContains('DATA TIDAK DAPAT DIAMBIL', array_column($sheets['Ringkasan'], 1));
    }

    public function testMinimumStockIsOptionalAndOnlyChangesWhenSent()
    {
        $this->addProduct(['product_name' => 'F4', 'quantity' => '10', 'min_quantity' => '5'], ['mysql:1', 'mysql_third:1']);
        $this->addProduct(['product_name' => 'Rabies']);
        $this->as('admin')->getJson('/api/stock-opname?branch_key=mysql:1')->assertJsonPath('*.min_quantity', [5, null]);
        $this->as('admin')->getJson('/api/stock-opname?branch_key=mysql_third:1')->assertJsonPath('0.min_quantity', 5);

        $edit = ['branch_key' => 'mysql:1', 'id' => 1, 'product_name' => 'F4', 'unit' => 'box'];
        $this->as('admin')->putJson('/api/stock-opname', $edit)->assertOk();
        $this->assertEquals(5, DB::table('stock_opname_products')->where('id', 1)->value('min_quantity'));
        $this->as('admin')->putJson('/api/stock-opname', $edit + ['min_quantity' => '1.000'])->assertStatus(422);
        $this->as('admin')->putJson('/api/stock-opname', $edit + ['min_quantity' => '2,5'])->assertOk();

        $sheet = $this->sheets('/api/stock-opname/generate-excel?branch_key=mysql:1&month=' . date('Y-m'))['Bintaro'];
        $this->assertSame('Batas Minimal', $sheet[4][7]);
        $this->assertEquals([10, 2.5], array_slice($sheet[5], 6, 2));

        // Mengubah jumlah tidak menyentuh batas, dan input kosong menghapusnya
        $this->setQuantity('dokter', 'hitung', '1')->assertOk();
        $this->assertEquals(2.5, DB::table('stock_opname_products')->where('id', 1)->value('min_quantity'));
        $this->as('admin')->putJson('/api/stock-opname', $edit + ['min_quantity' => ''])->assertOk();
        $this->assertNull(DB::table('stock_opname_products')->where('id', 1)->value('min_quantity'));
        $this->assertSame(2, DB::table('stock_opname_histories')->where('product_id', 1)->count());
    }

    public function testRestockIsTheGapBetweenMinimumAndCountedStock()
    {
        $this->as('admin')->postJson('/api/stock-opname', ['branch_keys' => ['mysql:1'], 'products' => [
            ['product_name' => 'Kurang', 'min_quantity' => '10'],
            ['product_name' => 'Pas', 'min_quantity' => '5'],
            ['product_name' => 'Lebih', 'min_quantity' => '5'],
            ['product_name' => 'Belum dihitung', 'min_quantity' => '5'],
            ['product_name' => 'Tanpa batas'],
        ]])->assertOk();

        $this->setQuantity('dokter', 'hitung', '3,5', 'mysql:1', 1)->assertOk();
        $this->setQuantity('resepsionis', 'hitung', '5', 'mysql:1', 2)->assertOk();
        $this->setQuantity('dokter', 'hitung', '8', 'mysql:1', 3)->assertOk();
        $this->setQuantity('dokter', 'hitung', '0', 'mysql:1', 5)->assertOk();

        $rows = $this->as('dokter')->getJson('/api/stock-opname?branch_key=mysql:1')->assertOk()->json();
        $this->assertEquals([6.5, 0, 0, null, null], array_column($rows, 'restock'));
    }

    public function testRestockInExcel()
    {
        $this->addProduct(['product_name' => 'F4', 'quantity' => '3', 'min_quantity' => '10']);
        $this->addProduct(['product_name' => 'Rabies', 'min_quantity' => '10']);

        $sheets = $this->sheets('/api/stock-opname/generate-excel?branch_key=all&month=' . date('Y-m'));
        $this->assertSame('Perlu Restock', $sheets['Bintaro'][4][8]);
        $this->assertEquals([7, null], [$sheets['Bintaro'][5][8], $sheets['Bintaro'][6][8]]);
        $this->assertSame('Produk Perlu Restock', $sheets['Ringkasan'][3][5]);
        $this->assertEquals(1, $sheets['Ringkasan'][4][5]);
    }

    public function testSubdomainWithoutLatestMigrationIsNotUsed()
    {
        Schema::connection('mysql_third')->table('stock_opname_products', function (Blueprint $table) {
            $table->dropColumn('min_quantity');
        });

        $this->as('admin')->getJson('/api/stock-opname/cabang')->assertOk()
            ->assertJsonPath('unavailable', ['hellovet.stellavet.net'])
            ->assertJsonCount(2, 'branches');
    }

    public function testDuplicateNamesAreSkippedPerBranch()
    {
        $this->addProduct(['product_name' => 'F4']);
        $this->as('admin')->postJson('/api/stock-opname', [
            'branch_keys' => ['mysql:1', 'mysql:2'],
            'products'    => [['product_name' => 'f4 '], ['product_name' => 'Rabies', 'unit' => 'botol']],
        ])->assertOk()->assertJson(['created' => 3, 'skipped' => 1]);
    }

    public function testMonthlyExcelShowsStockAtEndOfThatMonth()
    {
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->addProduct(['product_name' => 'F4', 'unit' => 'box', 'quantity' => '10']);
        $this->addProduct(['product_name' => '=1+1']);

        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->setQuantity('dokter', 'tambah', '20')->assertOk();
        Carbon::setTestNow('2026-11-30 23:59:59');
        $this->setQuantity('resepsionis', 'hitung', '25', 'mysql:1', 1, 'exp')->assertOk();

        Carbon::setTestNow('2026-12-01 00:00:00');
        $this->setQuantity('dokter', 'hitung', '0')->assertOk();
        $this->as('admin')->deleteJson('/api/stock-opname', ['branch_key' => 'mysql:1', 'id' => 1])->assertOk();

        $url = '/api/stock-opname/generate-excel?branch_key=mysql:1&month=';

        $october = $this->sheets($url . '2026-10', 'dokter')['Bintaro'];
        $this->assertEquals([1, 'F4', 'box', null, 10, 0, 10], array_slice($october[5], 0, 7));

        $november = $this->sheets($url . '2026-11', 'dokter');
        $this->assertSame('Cabang : Bintaro', $november['Bintaro'][1][0]);
        $this->assertSame('Bulan : November 2026', $november['Bintaro'][2][0]);
        $this->assertEquals([1, 'F4', 'box', 10, 20, -5, 25, null, null, 'exp', '30/11/2026 23:59', 'Resepsionis'], $november['Bintaro'][5]);
        // Teks yang mirip rumus tetap teks, dan produk yang belum dihitung stoknya kosong
        $this->assertSame('=1+1', $november['Bintaro'][6][1]);
        $this->assertNull($november['Bintaro'][6][6]);
        $this->assertCount(4 + 2, $november['Riwayat']);

        // Dihapus pada Desember: hilang dari rekap Desember, tetapi riwayatnya tetap ada
        $december = $this->sheets($url . '2026-12');
        $this->assertSame('=1+1', $december['Bintaro'][5][1]);
        $this->assertSame('F4 (dihapus)', $december['Riwayat'][4][2]);

        $this->as('admin')->getJson($url . '2027-01')->assertStatus(422);
        $this->as('admin')->getJson($url . '2026-13')->assertStatus(422);
    }

    public function testAdminExportsAllBranchesInOneFile()
    {
        DB::connection('mysql_third')->table('branches')->insert(['id' => 2, 'branch_name' => 'Bintaro', 'isDeleted' => 0]);
        $this->addProduct(['product_name' => 'F4', 'quantity' => '3'], ['mysql:1', 'mysql_third:1']);

        $sheets = $this->sheets('/api/stock-opname/generate-excel?branch_key=all&month=' . date('Y-m'));

        $this->assertSame(['Ringkasan', 'Bintaro', 'Radio Dalam', 'Bintaro (2)', 'Pasar Rebo', 'Riwayat'], array_keys($sheets));
        $this->assertEquals('F4', $sheets['Pasar Rebo'][5][1]);
    }
}
