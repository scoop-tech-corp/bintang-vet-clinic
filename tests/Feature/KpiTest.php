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
 * dan "mysql_third" (subdomain lain). Id user dan cabang sengaja dibuat sama.
 */
class KpiTest extends TestCase
{
    const COMPLAINTS = [1 => 'Periksa', 4 => 'Vaksin', 7 => 'Grooming', 8 => 'Pet hotel', 11 => 'Lainnya'];
    const SERVICES   = ['Periksa Umum' => 1, 'Free Periksa' => 1, 'Grooming Kucing' => 4, 'Jasa Operasi' => 3];
    const GROUPS     = [
        'Obat Racik'   => 'oral_suntik',
        'Suntik 1'     => 'oral_suntik',
        'Infus'        => 'suportif',
        'X-Ray'        => 'penunjang',
        'Vaksin F3'    => 'preventif',
        'Obat Cacing'  => 'preventif',
        'Operasi Kecil' => 'operasi',
        'Kasa'         => 'tidak_dinilai',
        'Baru'         => null,
    ];

    private $lastId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-07-05 10:00:00');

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
            $this->createTables($connection);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createTables(string $connection): void
    {
        $tables = [
            'branches'               => ['branch_name'],
            'users'                  => ['username', 'fullname', 'role', 'branch_id'],
            'complaints'             => ['name'],
            'registrations'          => ['id_number', 'complaint_id', 'complaint', 'other_complaint'],
            'check_up_results'       => ['patient_registration_id', 'status_outpatient_inpatient', 'user_id'],
            'service_categories'     => ['category_name'],
            'list_of_services'       => ['service_name', 'service_category_id'],
            'price_services'         => ['list_of_services_id'],
            'detail_service_patients' => ['check_up_result_id', 'price_service_id'],
            'medicine_groups'        => ['group_name', 'branch_id', 'user_id'],
            'price_medicine_groups'  => ['medicine_group_id'],
            'detail_medicine_group_check_up_results' => ['check_up_result_id', 'medicine_group_id'],
        ];
        foreach ($tables as $name => $columns) {
            Schema::connection($connection)->create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    preg_match('/_id$|_inpatient$/', $column)
                        ? $table->integer($column)->nullable()
                        : $table->string($column)->nullable();
                }
                $table->boolean('isDeleted')->default(false);
                $table->timestamp('deleted_at')->nullable();
                $table->timestamps();
            });
        }

        require_once database_path('migrations/2026_12_31_000001_add_kpi_category_to_medicine_groups_table.php');
        DB::setDefaultConnection($connection);
        (new \AddKpiCategoryToMedicineGroupsTable())->up();
        DB::setDefaultConnection('mysql');

        $db = DB::connection($connection);
        $db->table('branches')->insert(['id' => 1, 'branch_name' => "Cabang {$connection}"]);
        $db->table('users')->insert([
            ['id' => 1, 'username' => 'a', 'fullname' => 'Drh A', 'role' => 'dokter', 'branch_id' => 1],
            ['id' => 2, 'username' => 'b', 'fullname' => 'Drh B', 'role' => 'dokter', 'branch_id' => 1],
            ['id' => 3, 'username' => 'k', 'fullname' => 'Kasir', 'role' => 'resepsionis', 'branch_id' => 1],
        ]);
        foreach (self::COMPLAINTS as $id => $name) {
            $db->table('complaints')->insert(['id' => $id, 'name' => $name]);
        }
        foreach ([1 => 'Periksa', 3 => 'Tindakan', 4 => 'Grooming'] as $id => $name) {
            $db->table('service_categories')->insert(['id' => $id, 'category_name' => $name]);
        }
        // Id harga dibuat berbeda dari id masternya, supaya join yang keliru ketahuan
        foreach (array_keys(self::SERVICES) as $i => $name) {
            $db->table('list_of_services')->insert(['id' => $i + 1, 'service_name' => $name, 'service_category_id' => self::SERVICES[$name]]);
            $db->table('price_services')->insert(['id' => $i + 101, 'list_of_services_id' => $i + 1]);
        }
        foreach (array_keys(self::GROUPS) as $i => $name) {
            $db->table('medicine_groups')->insert(['id' => $i + 1, 'group_name' => $name, 'kpi_category' => self::GROUPS[$name], 'branch_id' => 1]);
            $db->table('price_medicine_groups')->insert(['id' => $i + 101, 'medicine_group_id' => $i + 1]);
        }
    }

    private function visit(array $services, array $groups = [], array $extra = []): int
    {
        $extra += ['doctor' => 1, 'complaint' => 1, 'other' => null, 'inpatient' => 0, 'date' => '2026-06-15 10:00:00', 'on' => 'mysql', 'deleted' => 0];
        $db = DB::connection($extra['on']);
        $id = ++$this->lastId;

        $db->table('registrations')->insert(['id' => $id + 500, 'id_number' => "R{$id}", 'complaint_id' => $extra['complaint'], 'other_complaint' => $extra['other']]);
        $db->table('check_up_results')->insert([
            'id' => $id, 'patient_registration_id' => $id + 500, 'status_outpatient_inpatient' => $extra['inpatient'],
            'user_id' => $extra['doctor'], 'created_at' => $extra['date'], 'isDeleted' => $extra['deleted'],
        ]);
        foreach ($services as $name) {
            $db->table('detail_service_patients')->insert(['check_up_result_id' => $id, 'price_service_id' => array_search($name, array_keys(self::SERVICES)) + 101]);
        }
        foreach ($groups as $name) {
            $db->table('detail_medicine_group_check_up_results')->insert([
                'check_up_result_id' => $id, 'medicine_group_id' => array_search($name, array_keys(self::GROUPS)) + 101, 'created_at' => $extra['date'],
            ]);
        }

        return $id;
    }

    private function visits(int $times, array $services, array $groups = [], array $extra = []): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->visit($services, $groups, $extra);
        }
    }

    private function as(string $role): self
    {
        $user = User::firstOrCreate(['username' => "login-{$role}"], ['fullname' => ucfirst($role), 'role' => $role, 'branch_id' => 1]);

        return $this->withHeaders(['Authorization' => 'Bearer ' . JWTAuth::fromUser($user), 'Accept' => 'application/json']);
    }

    /** Nilai yang didapat setiap kunjungan dokter A bulan Juni: [id => [jenis, nilai]] */
    private function evaluated(): array
    {
        $rows = $this->as('admin')->getJson('/api/kpi/detail?month=2026-06&key=mysql:1')->assertOk()->json();

        return array_column(array_map(function ($v) {
            return ['id' => $v['id'], 'result' => [$v['type'], $v['scores']]];
        }, $rows), 'result', 'id');
    }

    public function testOnlyAdminHasAccess()
    {
        foreach (['dokter', 'resepsionis', 'paramedis', 'admin_gudang'] as $role) {
            $this->as($role)->getJson('/api/kpi?month=2026-06')->assertStatus(403);
            $this->as($role)->getJson('/api/kpi/detail?month=2026-06&key=mysql:1')->assertStatus(403);
            $this->as($role)->getJson('/api/kpi/kategori?month=2026-06')->assertStatus(403);
            $this->as($role)->putJson('/api/kpi/kategori', ['names' => ['Baru'], 'category' => 'suportif'])->assertStatus(403);
            $this->as($role)->getJson('/api/kpi/generate-excel?month=2026-06')->assertStatus(403);
        }
        $this->flushHeaders()->getJson('/api/kpi?month=2026-06')->assertStatus(401);
        $this->assertNull(DB::table('medicine_groups')->where('group_name', 'Baru')->value('kpi_category'));
    }

    public function testExamNeedsPaidPeriksaService()
    {
        $expected = [
            $this->visit(['Periksa Umum'], ['Obat Racik', 'Suntik 1', 'Infus'])        => ['periksa', ['oral_suntik', 'suportif']],
            $this->visit(['Free Periksa'], ['Obat Racik'])                              => [null, []],
            $this->visit(['Free Periksa', 'Periksa Umum'], ['X-Ray', 'Kasa', 'Baru'])   => ['periksa', ['penunjang']],
            $this->visit(['Jasa Operasi'], ['Obat Racik'])                              => [null, []],
            // Pasien periksa tidak dihitung lagi sebagai pasien sehat
            $this->visit(['Periksa Umum'], ['Obat Cacing'], ['complaint' => 4])         => ['periksa', []],
        ];

        $this->assertEquals($expected, $this->evaluated());
    }

    public function testInpatientCountsOnlyWithoutSurgery()
    {
        $expected = [
            $this->visit(['Periksa Umum'], ['Infus'], ['inpatient' => 1])                 => ['periksa', ['suportif', 'rawat_inap']],
            $this->visit(['Periksa Umum'], ['Operasi Kecil', 'Infus'], ['inpatient' => 1]) => ['periksa', ['suportif']],
            $this->visit(['Free Periksa'], [], ['inpatient' => 1, 'complaint' => 8])       => [null, []],
        ];

        $this->assertEquals($expected, $this->evaluated());
    }

    public function testPreventionMustGoBeyondThePurposeOfTheVisit()
    {
        $other    = function ($text) { return ['complaint' => 11, 'other' => $text]; };
        $expected = [
            $this->visit([], ['Vaksin F3'], ['complaint' => 4])                          => ['sehat', []],
            $this->visit([], ['Vaksin F3', 'Obat Cacing'], ['complaint' => 4])           => ['sehat', ['preventif']],
            $this->visit(['Grooming Kucing'], [], ['complaint' => 7])                    => ['sehat', []],
            $this->visit(['Grooming Kucing'], ['Vaksin F3'], ['complaint' => 7])         => ['sehat', ['preventif']],
            $this->visit(['Grooming Kucing'], [], ['complaint' => 8])                    => ['sehat', ['preventif']],
            $this->visit(['Free Periksa'], ['Obat Cacing'], $other('mau Cek Up aja'))    => ['sehat', ['preventif']],
            $this->visit([], ['Obat Cacing'], $other('vaskin kedua'))                    => ['sehat', ['preventif']],
            $this->visit([], ['Vaksin F3'], $other('check-up, baru adopsi'))             => ['sehat', ['preventif']],
            $this->visit(['Jasa Operasi'], ['Operasi Kecil'], ['complaint' => 8])        => [null, []],
            $this->visit([], ['Obat Cacing'], $other('muntah'))                          => [null, []],
        ];

        $this->assertEquals($expected, $this->evaluated());
    }

    public function testTotalRankAndMinimumPatients()
    {
        // Drh A: oral 12/16, suportif 8/16, penunjang 4/16, rawat inap 0/16, preventif 10/20 => 40%
        $this->visits(4, ['Periksa Umum'], ['Obat Racik', 'Infus', 'X-Ray']);
        $this->visits(4, ['Periksa Umum'], ['Suntik 1', 'Infus']);
        $this->visits(4, ['Periksa Umum'], ['Suntik 1']);
        $this->visits(4, ['Periksa Umum']);
        $this->visits(10, [], ['Vaksin F3'], ['complaint' => 4]);
        $this->visits(10, [], ['Obat Cacing'], ['complaint' => 4]);
        // Tidak ikut dihitung: bulan lain, data terhapus, dan akun selain dokter
        $this->visit(['Periksa Umum'], ['Obat Racik'], ['date' => '2026-05-31 23:59:59']);
        $this->visit(['Periksa Umum'], ['Obat Racik'], ['date' => '2026-07-01 00:00:00']);
        $this->visit(['Periksa Umum'], ['Obat Racik'], ['deleted' => 1]);
        $this->visits(20, ['Periksa Umum'], ['Obat Racik'], ['doctor' => 3]);

        // Drh B: pasien sehat hanya 14, belum bisa dinilai
        $this->visits(15, ['Periksa Umum'], ['Obat Racik'], ['doctor' => 2]);
        $this->visits(14, [], ['Obat Cacing'], ['doctor' => 2, 'complaint' => 4]);

        // Subdomain lain: A 40% juga (oral & preventif 100%), B 60%
        $this->visits(15, ['Periksa Umum'], ['Obat Racik'], ['on' => 'mysql_third']);
        $this->visits(15, [], ['Obat Cacing'], ['complaint' => 4, 'on' => 'mysql_third']);
        $this->visits(15, ['Periksa Umum'], ['Obat Racik', 'Infus'], ['doctor' => 2, 'on' => 'mysql_third']);
        $this->visits(15, [], ['Obat Cacing'], ['doctor' => 2, 'complaint' => 4, 'on' => 'mysql_third']);

        $data = $this->as('admin')->getJson('/api/kpi?month=2026-06')->assertOk()->json();

        $this->assertSame([], $data['unavailable']);
        $this->assertSame(0, $data['uncategorized']);
        $this->assertEquals([
            ['mysql_third:2', 0.6, 1],
            ['mysql:1', 0.4, 2],
            ['mysql_third:1', 0.4, 2],
            ['mysql:2', null, null],
        ], array_map(function ($d) { return [$d['key'], $d['total'], $d['rank']]; }, $data['doctors']));

        $a = $data['doctors'][1];
        $this->assertEquals(['periksa' => 16, 'sehat' => 20], $a['patients']);
        $this->assertEquals(['count' => 12, 'total' => 16, 'percent' => 0.75], $a['scores']['oral_suntik']);
        $this->assertEquals(['count' => 10, 'total' => 20, 'percent' => 0.5], $a['scores']['preventif']);
        $this->assertSame('Cabang mysql_third', $data['doctors'][0]['branch_name']);

        $file = $this->as('admin')->get('/api/kpi/generate-excel?month=2026-06')->assertOk()->baseResponse->getFile()->getPathname();
        $rows = IOFactory::load($file)->getActiveSheet()->toArray(null, false, false);
        unlink($file);
        $this->assertSame('BULAN JUNI 2026', $rows[2][0]);
        $this->assertEquals([2, 'Drh A', 'Cabang mysql', 12, 16, 0.75, 8, 16, 0.5, 4, 16, 0.25, 10, 20, 0.5, 0, 16, 0, 0.4, 2], $rows[7]);
        $this->assertEquals([null, null], array_slice($rows[9], -2));
    }

    public function testCategoryAppliesToTheSameNameEverywhere()
    {
        DB::table('medicine_groups')->insert(['id' => 50, 'group_name' => ' baru ', 'branch_id' => 2]);
        $this->visit(['Periksa Umum'], ['Baru']);
        $this->visit(['Periksa Umum'], ['Baru'], ['date' => '2026-05-10 10:00:00']);
        $this->as('admin')->getJson('/api/kpi?month=2026-06')->assertJson(['uncategorized' => 1]);

        $first = $this->as('admin')->getJson('/api/kpi/kategori?month=2026-06')->assertOk()->json('groups')[0];
        $this->assertEquals(['name' => 'Baru', 'branches' => 3, 'used' => 1, 'category' => null], $first);

        $this->as('admin')->putJson('/api/kpi/kategori', ['names' => ['Baru'], 'category' => 'suportif'])->assertOk();
        foreach (['mysql' => 2, 'mysql_third' => 1] as $connection => $count) {
            $this->assertSame($count, DB::connection($connection)->table('medicine_groups')->whereRaw('LOWER(TRIM(group_name)) = ?', ['baru'])->where('kpi_category', 'suportif')->count());
        }
        $this->as('admin')->getJson('/api/kpi?month=2026-06')->assertJson(['uncategorized' => 0]);

        // Belum seragam antar cabang: diminta pilih ulang
        DB::table('medicine_groups')->where('id', 50)->update(['kpi_category' => 'penunjang']);
        $this->assertNull(collect($this->as('admin')->getJson('/api/kpi/kategori?month=2026-06')->json('groups'))->firstWhere('name', 'Baru')['category']);

        $this->as('admin')->putJson('/api/kpi/kategori', ['names' => ['Baru'], 'category' => null])->assertOk();
        $this->assertSame(0, DB::table('medicine_groups')->whereIn('id', [9, 50])->whereNotNull('kpi_category')->count());
        $this->as('admin')->putJson('/api/kpi/kategori', ['names' => ['Baru'], 'category' => 'asal'])->assertStatus(422);
        $this->as('admin')->putJson('/api/kpi/kategori', ['names' => []])->assertStatus(422);
    }

    public function testCategoryFromKelompokObatMenu()
    {
        Schema::table('medicine_groups', function (Blueprint $table) {
            $table->integer('user_update_id')->nullable();
        });
        $add = function (array $body) {
            return $this->as('admin')->postJson('/api/kelompok-obat', $body);
        };

        // Kosong: ikut kategori kelompok bernama sama
        $add(['nama_grup' => 'infus', 'cabang' => '[2]'])->assertOk();
        $this->assertSame('suportif', DB::table('medicine_groups')->where('branch_id', 2)->value('kpi_category'));

        $add(['nama_grup' => 'USG', 'cabang' => '[1,2]', 'kategori_kpi' => 'penunjang'])->assertOk();
        $this->assertSame(2, DB::table('medicine_groups')->where('group_name', 'USG')->where('kpi_category', 'penunjang')->count());
        $add(['nama_grup' => 'Lain', 'cabang' => '[1]', 'kategori_kpi' => 'asal'])->assertStatus(422);

        $id   = DB::table('medicine_groups')->where('group_name', 'USG')->value('id');
        $edit = ['id' => $id, 'nama_grup' => 'USG', 'cabang_id' => 1];
        $this->as('admin')->putJson('/api/kelompok-obat', $edit)->assertOk();
        $this->assertSame(2, DB::table('medicine_groups')->where('kpi_category', 'penunjang')->where('group_name', 'USG')->count());
        $this->as('admin')->putJson('/api/kelompok-obat', $edit + ['kategori_kpi' => ''])->assertOk();
        $this->assertSame(0, DB::table('medicine_groups')->whereNotNull('kpi_category')->where('group_name', 'USG')->count());
    }

    public function testOtherSubdomainMayBeUnavailable()
    {
        $this->visit(['Periksa Umum'], ['Obat Racik']);
        Schema::connection('mysql_third')->table('medicine_groups', function (Blueprint $table) {
            $table->dropColumn('kpi_category');
        });

        $data = $this->as('admin')->getJson('/api/kpi?month=2026-06')->assertOk()->json();
        $this->assertSame(['hellovet.stellavet.net'], $data['unavailable']);
        $this->assertSame(['mysql:1'], array_column($data['doctors'], 'key'));
        $this->as('admin')->getJson('/api/kpi/detail?month=2026-06&key=mysql_third:1')->assertStatus(404);
    }

    public function testInvalidInput()
    {
        foreach (['', '2026-13', '2026-6', 'abc', '2026-08', '2026-06-01'] as $month) {
            $this->as('admin')->getJson("/api/kpi?month={$month}")->assertStatus(422);
        }
        $this->as('admin')->getJson('/api/kpi?month=2026-07')->assertOk()->assertJson(['doctors' => []]);
        foreach (['', 'mysql', 'mysql:x', 'sqlite:1', 'mysql:1 or 1=1'] as $key) {
            $this->as('admin')->getJson('/api/kpi/detail?month=2026-06&key=' . urlencode($key))->assertStatus(404);
        }
    }
}
