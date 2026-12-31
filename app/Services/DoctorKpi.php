<?php

namespace App\Services;

use App\Models\MedicineGroup;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Nilai KPI dokter per bulan, dihitung dari Hasil Pemeriksaan.
 *
 * Pasien periksa: jasanya mengandung kata "periksa", selain "free periksa".
 * Menjadi pembagi Oral & Suntik, Suportif, Penunjang, dan Rawat Inap.
 *
 * Pasien sehat: datang untuk grooming, pet hotel, vaksin, cek up, atau baru
 * diadopsi, dan bukan pasien periksa. Menjadi pembagi Preventif.
 */
class DoctorKpi
{
    // Di bawah jumlah ini dokter belum bisa dinilai
    const MIN_PATIENTS = 15;

    const EXAM    = 'periksa';
    const HEALTHY = 'sehat';

    // Nilai => jenis pasien yang menjadi pembaginya
    const SCORES = [
        'oral_suntik' => self::EXAM,
        'suportif'    => self::EXAM,
        'penunjang'   => self::EXAM,
        'preventif'   => self::HEALTHY,
        'rawat_inap'  => self::EXAM,
    ];

    const LABELS = [
        'oral_suntik' => 'Oral & Suntik',
        'suportif'    => 'Suportif',
        'penunjang'   => 'Penunjang',
        'preventif'   => 'Preventif',
        'rawat_inap'  => 'Rawat Inap Tanpa Operasi',
    ];

    // Tujuan kunjungan pasien sehat dibaca dari keluhan, termasuk salah ketik yang sering muncul
    const PURPOSES = [
        'vaksin'   => '/\bva[ksc]+\w*in/',
        'grooming' => '/gro+m/',
        'hotel'    => '/hotel|titip/',
        'cek_up'   => '/(cek|che?c?k)\s*-?\s*up|adop/',
    ];

    /** Semua hasil pemeriksaan dokter pada bulan tersebut, beserta nilai yang didapat tiap kunjungan */
    public static function visits(string $connection, Carbon $month, ?int $userId = null): Collection
    {
        $results = function () use ($connection, $month, $userId) {
            return DB::connection($connection)->table('check_up_results as c')
                ->join('users as u', 'u.id', '=', 'c.user_id')
                ->where('u.role', 'dokter')
                ->where('c.isDeleted', 0)
                ->where('c.created_at', '>=', $month->copy()->startOfMonth())
                ->where('c.created_at', '<', $month->copy()->startOfMonth()->addMonth())
                ->when($userId, function ($q) use ($userId) {
                    $q->where('c.user_id', $userId);
                });
        };

        $services = $results()
            ->join('detail_service_patients as d', 'd.check_up_result_id', '=', 'c.id')
            ->join('price_services as p', 'p.id', '=', 'd.price_service_id')
            ->join('list_of_services as s', 's.id', '=', 'p.list_of_services_id')
            ->join('service_categories as sc', 'sc.id', '=', 's.service_category_id')
            ->where('d.isDeleted', 0)
            ->orderBy('d.id')
            ->get(['c.id', 's.service_name as name', 'sc.category_name as category'])
            ->groupBy('id');

        $groups = $results()
            ->join('detail_medicine_group_check_up_results as d', 'd.check_up_result_id', '=', 'c.id')
            ->join('price_medicine_groups as p', 'p.id', '=', 'd.medicine_group_id')
            ->join('medicine_groups as g', 'g.id', '=', 'p.medicine_group_id')
            ->where('d.isDeleted', 0)
            ->orderBy('d.id')
            ->get(['c.id', 'g.group_name as name', 'g.kpi_category as category'])
            ->groupBy('id');

        return $results()
            ->join('branches as b', 'b.id', '=', 'u.branch_id')
            ->join('registrations as r', 'r.id', '=', 'c.patient_registration_id')
            ->leftJoin('complaints as k', 'k.id', '=', 'r.complaint_id')
            ->orderBy('c.id')
            ->get([
                'c.id', 'c.user_id', 'c.created_at', 'c.status_outpatient_inpatient as inpatient',
                'u.fullname as doctor', 'b.branch_name', 'r.id_number as number',
                'r.complaint', 'k.name as complaint_name', 'r.other_complaint',
            ])
            ->map(function ($row) use ($services, $groups) {
                $row->complaint = $row->complaint_name === null
                    ? $row->complaint
                    : ($row->complaint_name === 'Lainnya' && $row->other_complaint ? $row->other_complaint : $row->complaint_name);
                $row->inpatient = (bool) $row->inpatient;
                $row->services  = $services->get($row->id, collect());
                $row->groups    = $groups->get($row->id, collect());

                return self::evaluate($row);
            });
    }

    private static function evaluate(object $visit): object
    {
        $categories = $visit->groups->pluck('category');
        $isSurgery  = $categories->contains('operasi');

        $isExam = $visit->services->contains(function ($s) {
            $name = Str::lower($s->name);
            return Str::contains($name, 'periksa') && !Str::contains($name, 'free');
        });

        $visit->type   = null;
        $visit->scores = [];

        if ($isExam) {
            $visit->type   = self::EXAM;
            $visit->scores = $categories->intersect(['oral_suntik', 'suportif', 'penunjang'])->unique()->values()->all();
            if ($visit->inpatient && !$isSurgery) {
                $visit->scores[] = 'rawat_inap';
            }
            return $visit;
        }

        $purposes = array_keys(array_filter(self::PURPOSES, function ($pattern) use ($visit) {
            return preg_match($pattern, Str::lower((string) $visit->complaint));
        }));
        if ($purposes && !$isSurgery && !$visit->inpatient) {
            $visit->type = self::HEALTHY;
            if (self::hasExtraPrevention($visit, $purposes)) {
                $visit->scores[] = 'preventif';
            }
        }

        return $visit;
    }

    // Vaksin untuk pasien yang memang datang untuk vaksin tidak dihitung, begitu juga grooming
    private static function hasExtraPrevention(object $visit, array $purposes): bool
    {
        $forVaccine  = in_array('vaksin', $purposes, true);
        $forGrooming = in_array('grooming', $purposes, true);

        $extraGroup = $visit->groups->contains(function ($g) use ($forVaccine, $forGrooming) {
            $name = Str::lower($g->name);
            return $g->category === 'preventif'
                && !($forVaccine && preg_match(self::PURPOSES['vaksin'], $name))
                && !($forGrooming && preg_match('/gro+m|cukur|potong/', $name));
        });

        return $extraGroup || (!$forGrooming && $visit->services->contains(function ($s) {
            return Str::lower($s->category) === 'grooming';
        }));
    }

    /** Ringkasan per dokter dari satu database */
    public static function summarize(Collection $visits, string $connection, string $source): Collection
    {
        return $visits->groupBy('user_id')->map(function ($visits, $userId) use ($connection, $source) {
            $patients = [
                self::EXAM    => $visits->where('type', self::EXAM)->count(),
                self::HEALTHY => $visits->where('type', self::HEALTHY)->count(),
            ];

            $scores = [];
            foreach (self::SCORES as $score => $type) {
                $count = $visits->filter(function ($v) use ($score) {
                    return in_array($score, $v->scores, true);
                })->count();
                $scores[$score] = [
                    'count'   => $count,
                    'total'   => $patients[$type],
                    'percent' => $patients[$type] ? $count / $patients[$type] : null,
                ];
            }

            $isRated = min($patients) >= self::MIN_PATIENTS;

            return [
                'key'         => "{$connection}:{$userId}",
                'name'        => $visits->last()->doctor,
                'branch_name' => $visits->last()->branch_name,
                'source'      => $source,
                'patients'    => $patients,
                'scores'      => $scores,
                // Dibulatkan agar nilai yang sama di layar selalu mendapat rank yang sama
                'total'       => $isRated ? round(array_sum(array_column($scores, 'percent')) / count($scores), 4) : null,
                'rank'        => null,
            ];
        })->values();
    }

    /** Rank seperti RANK di Excel: nilai sama mendapat rank sama, rank berikutnya dilompati */
    public static function rank(Collection $doctors): Collection
    {
        $totals = $doctors->pluck('total')->filter(function ($total) {
            return $total !== null;
        });

        return $doctors->map(function ($doctor) use ($totals) {
            if ($doctor['total'] !== null) {
                $doctor['rank'] = 1 + $totals->filter(function ($total) use ($doctor) {
                    return $total > $doctor['total'];
                })->count();
            }
            return $doctor;
        })->sort(function ($a, $b) {
            return [$a['rank'] ?? PHP_INT_MAX, Str::lower($a['name'])] <=> [$b['rank'] ?? PHP_INT_MAX, Str::lower($b['name'])];
        })->values();
    }

    /** Nama kelompok obat di satu database: [kunci nama => nama, jumlah cabang, dipakai bulan itu, kategori] */
    public static function groupNames(string $connection, Carbon $month): array
    {
        $used = DB::connection($connection)->table('detail_medicine_group_check_up_results as d')
            ->join('price_medicine_groups as p', 'p.id', '=', 'd.medicine_group_id')
            ->where('d.isDeleted', 0)
            ->where('d.created_at', '>=', $month->copy()->startOfMonth())
            ->where('d.created_at', '<', $month->copy()->startOfMonth()->addMonth())
            ->groupBy('p.medicine_group_id')
            ->selectRaw('p.medicine_group_id as id, count(*) as total')
            ->pluck('total', 'id');

        $names = [];
        $rows  = DB::connection($connection)->table('medicine_groups')->where('isDeleted', 0)->orderBy('id')->get(['id', 'group_name', 'kpi_category']);
        foreach ($rows as $row) {
            $key = MedicineGroup::nameKey($row->group_name);
            $names[$key] = $names[$key] ?? ['name' => trim($row->group_name), 'branches' => 0, 'used' => 0, 'categories' => []];
            $names[$key]['branches']++;
            $names[$key]['used'] += (int) ($used[$row->id] ?? 0);
            $names[$key]['categories'][] = $row->kpi_category;
        }

        return $names;
    }
}
