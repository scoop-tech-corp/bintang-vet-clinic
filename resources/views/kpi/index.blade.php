@extends('layout.master')

@section('css-content')
<link rel="stylesheet" type="text/css" href="{{ asset('main/css/kpi.css') }}?v={{ filemtime(public_path('main/css/kpi.css')) }}">
@endsection

@section('content')
<div class="box box-info" id="kpi-app">
  <div class="box-header">
    <h3 class="box-title">KPI Dokter</h3>
  </div>

  <div class="box-body">
    <ul class="nav nav-tabs kpi-tabs">
      <li :class="{ active: tab === 'nilai' }"><a href="#" @click.prevent="openTab('nilai')">Penilaian</a></li>
      <li :class="{ active: tab === 'kategori' }"><a href="#" @click.prevent="openTab('kategori')">Kategori Obat</a></li>
    </ul>

    <div v-if="alert.message" class="alert kpi-message" :class="alert.success ? 'alert-success' : 'alert-danger'">
      <button type="button" class="close" @click="alert.message = ''">&times;</button>
      @{{ alert.message }}
    </div>
    <div v-if="unavailable.length" class="alert alert-warning">
      Data dari @{{ unavailable.join(', ') }} belum bisa diambil, jadi tidak ikut dihitung di sini.
    </div>

    {{-- Penilaian --}}
    <div v-show="tab === 'nilai'">
      <div class="kpi-toolbar">
        <div class="form-group">
          <label for="kpi-month">Bulan</label>
          <select id="kpi-month" class="form-control" v-model="month" @change="loadDoctors">
            <option v-for="m in monthOptions" :key="m.value" :value="m.value">@{{ m.label }}</option>
          </select>
        </div>
        <div class="form-group">
          <label for="kpi-branch">Cabang</label>
          <select id="kpi-branch" class="form-control" v-model="branch">
            <option value="">Semua cabang</option>
            <option v-for="b in branchOptions" :key="b" :value="b">@{{ b }}</option>
          </select>
        </div>
        <div class="form-group">
          <label for="kpi-search">Cari dokter</label>
          <input id="kpi-search" type="text" class="form-control" v-model="keyword" placeholder="Nama dokter">
        </div>
        <button type="button" class="btn btn-success" @click="downloadExcel" :disabled="downloading || !doctors.length">
          <i class="fa fa-file-excel-o"></i> @{{ downloading ? 'Menyiapkan...' : 'Download Excel' }}
        </button>
      </div>

      <div v-if="uncategorized" class="alert alert-warning">
        @{{ uncategorized }} kelompok obat yang dipakai bulan ini belum punya kategori, jadi nilai di bawah belum lengkap.
        <a href="#" class="kpi-fill" @click.prevent="fillCategories">Isi kategori</a>
      </div>

      <div class="table-responsive">
        <table class="table table-striped kpi-table">
          <thead>
            <tr>
              <th>Rank</th>
              <th>Dokter</th>
              <th v-for="(label, score) in labels" :key="score">@{{ label }}</th>
              <th>Total</th>
              <th>Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!filteredDoctors.length" class="text-center">
              <td :colspan="4 + Object.keys(labels).length">@{{ emptyDoctors }}</td>
            </tr>
            <tr v-for="d in filteredDoctors" :key="d.key">
              <td class="kpi-rank">@{{ d.rank || '-' }}</td>
              <td class="kpi-name"><strong>@{{ d.name }}</strong><small>@{{ d.branch_name }}</small></td>
              <td v-for="(label, score) in labels" :key="score" class="kpi-score" :data-label="label">
                <span>@{{ percent(d.scores[score].percent) }}</span>
                <small>@{{ d.scores[score].count }} dari @{{ d.scores[score].total }}</small>
              </td>
              <td class="kpi-total" data-label="Total">
                <strong v-if="d.total !== null">@{{ percent(d.total, 2) }}</strong>
                <small v-else>@{{ notRatedReason(d) }}</small>
              </td>
              <td class="kpi-action">
                <button type="button" class="btn btn-default" @click="openDetail(d)"><i class="fa fa-list"></i> Detail</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="kpi-rules">
        <a href="#" @click.prevent="showRules = !showRules">@{{ showRules ? 'Sembunyikan' : 'Lihat' }} cara penilaian</a>
        <ul v-if="showRules">
          <li><strong>Pasien periksa:</strong> jasanya mengandung kata "Periksa", selain "Free Periksa".</li>
          <li><strong>Oral &amp; Suntik, Suportif, Penunjang:</strong> pasien periksa yang mendapat minimal satu kelompok obat dengan kategori tersebut.</li>
          <li><strong>Rawat Inap Tanpa Operasi:</strong> pasien periksa yang dirawat inap dan tidak punya kelompok obat berkategori Operasi.</li>
          <li><strong>Preventif:</strong> pasien sehat (grooming, pet hotel, vaksin, cek up, baru diadopsi) yang mendapat tambahan di luar tujuan kunjungannya. Contoh: datang untuk vaksin, lalu mendapat obat cacing.</li>
          <li><strong>Total:</strong> rata-rata lima nilai di atas. Vaksin Lengkap tidak dihitung.</li>
          <li><strong>Syarat:</strong> minimal @{{ minPatients }} pasien periksa dan @{{ minPatients }} pasien sehat dalam sebulan. Rank dihitung dari semua cabang.</li>
        </ul>
      </div>
    </div>

    {{-- Kategori kelompok obat --}}
    <div v-show="tab === 'kategori'">
      <p class="text-muted">Satu kategori berlaku untuk nama kelompok yang sama di semua cabang.</p>
      <div class="kpi-toolbar">
        <div class="form-group">
          <label for="kpi-group-search">Cari kelompok obat</label>
          <input id="kpi-group-search" type="text" class="form-control" v-model="groupKeyword" placeholder="Contoh: operasi">
        </div>
        <div class="form-group">
          <label for="kpi-group-filter">Tampilkan</label>
          <select id="kpi-group-filter" class="form-control" v-model="groupFilter">
            <option value="semua">Semua (@{{ groups.length }})</option>
            <option value="">Belum diisi (@{{ countCategory(null) }})</option>
            <option v-for="(label, key) in categories" :key="key" :value="key">@{{ label }} (@{{ countCategory(key) }})</option>
          </select>
        </div>
        <div class="form-group">
          <label for="kpi-bulk">Kategori untuk yang dicentang</label>
          <select id="kpi-bulk" class="form-control" v-model="bulkCategory">
            <option value="">Pilih kategori</option>
            <option v-for="(label, key) in categories" :key="key" :value="key">@{{ label }}</option>
          </select>
        </div>
        <button type="button" class="btn btn-info" @click="saveBulk" :disabled="saving || !checked.length || !bulkCategory">
          Simpan @{{ checked.length ? '(' + checked.length + ')' : '' }}
        </button>
      </div>

      <table class="table table-striped kpi-group-table">
        <thead>
          <tr>
            <th class="kpi-check"><input type="checkbox" :checked="allChecked" @change="toggleAll" :disabled="!filteredGroups.length" aria-label="Centang semua yang tampil"></th>
            <th>Kelompok Obat</th>
            <th>Kategori KPI</th>
            <th class="kpi-used">Dipakai</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="!filteredGroups.length" class="text-center"><td colspan="4">@{{ emptyGroups }}</td></tr>
          <tr v-for="(g, i) in filteredGroups" :key="g.name">
            <td class="kpi-check"><input type="checkbox" :id="'kpi-g' + i" :value="g.name" v-model="checked" :aria-label="g.name"></td>
            <td><label :for="'kpi-g' + i">@{{ g.name }}</label></td>
            <td>
              <select class="form-control" :class="{ 'kpi-empty': !g.category }" :value="g.category || ''" :disabled="saving" @change="saveOne(g, $event)" :aria-label="'Kategori ' + g.name">
                <option value="">Belum diisi</option>
                <option v-for="(label, key) in categories" :key="key" :value="key">@{{ label }}</option>
              </select>
            </td>
            <td class="kpi-used">@{{ g.used }}x</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  {{-- Rincian pasien satu dokter --}}
  <div class="modal fade" id="modal-kpi-detail">
    <div class="modal-dialog modal-lg">
      <div class="modal-content">
        <div class="modal-header">
          <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
          <h4 class="modal-title">@{{ selected.name }}, @{{ monthLabel }}</h4>
        </div>
        <div class="modal-body">
          <div class="form-group">
            <label for="kpi-detail-filter">Tampilkan</label>
            <select id="kpi-detail-filter" class="form-control" v-model="detailFilter">
              <option value="periksa">Pasien periksa (@{{ countType('periksa') }})</option>
              <option value="sehat">Pasien sehat (@{{ countType('sehat') }})</option>
              <option value="">Tidak dihitung (@{{ countType(null) }})</option>
            </select>
          </div>
          <p v-if="!filteredVisits.length" class="text-center text-muted">@{{ detailText }}</p>
          <div v-for="v in filteredVisits" :key="v.id" class="kpi-visit">
            <div class="kpi-visit-head"><strong>@{{ v.number }}</strong> <span>@{{ v.date }}</span></div>
            <div>Keluhan: @{{ v.complaint || '-' }}<template v-if="v.inpatient">, rawat inap</template></div>
            <div>Jasa: @{{ v.services.join(', ') || '-' }}</div>
            <div v-if="v.groups.length">Obat:
              <span v-for="(g, i) in v.groups" :key="i">@{{ i ? ', ' : '' }}@{{ g.name }} <small :class="{ 'kpi-empty': !g.category }">(@{{ g.category || 'belum ada kategori' }})</small></span>
            </div>
            <div v-if="v.type" class="kpi-visit-scores">
              <span v-for="score in scoresOf(v.type)" :key="score" class="label" :class="v.scores.includes(score) ? 'label-success' : 'label-default'">
                <i class="fa" :class="v.scores.includes(score) ? 'fa-check' : 'fa-times'"></i> @{{ labels[score] }}
              </span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
@endsection

@section('vue-content')
<script src="{{ asset('main/js/kpi/kpi-vue.js') }}?v={{ filemtime(public_path('main/js/kpi/kpi-vue.js')) }}"></script>
@endsection
