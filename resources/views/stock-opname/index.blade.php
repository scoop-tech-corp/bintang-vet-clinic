@extends('layout.master')

@section('css-content')
<link rel="stylesheet" type="text/css" href="{{ asset('main/css/stock-opname.css') }}?v={{ filemtime(public_path('main/css/stock-opname.css')) }}">
@endsection

@section('content')
<div class="box box-info" id="stock-opname-app">
  <div class="box-header">
    <h3 class="box-title">Stock Opname</h3>

    <div class="so-toolbar" :class="{ 'so-toolbar-admin': isAdmin }">
      <div class="form-group so-branch">
        <label for="so-branch">Cabang</label>
        <select id="so-branch" class="form-control" v-model="branchKey" :disabled="!isAdmin" @change="loadProducts">
          <optgroup v-for="group in branchGroups" :key="group.source" :label="group.source">
            <option v-for="b in group.branches" :key="b.key" :value="b.key">@{{ b.branch_name }}</option>
          </optgroup>
        </select>
      </div>
      <div class="form-group so-search">
        <label for="so-search">Cari produk</label>
        <input id="so-search" type="text" class="form-control" v-model="keyword" placeholder="Nama produk">
      </div>
      <button v-if="isAdmin" type="button" class="btn btn-info" @click="openAdd">
        <i class="fa fa-plus"></i> Tambah Produk
      </button>

      <div class="so-export">
        <div class="form-group" v-if="isAdmin">
          <label for="so-export-branch">Cabang di Excel</label>
          <select id="so-export-branch" class="form-control" v-model="exportScope">
            <option value="current">Cabang yang dipilih</option>
            <option value="all">Semua cabang</option>
          </select>
        </div>
        <div class="form-group">
          <label for="so-month">Bulan</label>
          <select id="so-month" class="form-control" v-model="month">
            <option v-for="m in monthOptions" :key="m.value" :value="m.value">@{{ m.label }}</option>
          </select>
        </div>
        <button type="button" class="btn btn-success" @click="downloadExcel" :disabled="downloading || !branchKey">
          <i class="fa fa-file-excel-o"></i> @{{ downloading ? 'Menyiapkan...' : 'Download Excel' }}
        </button>
      </div>
    </div>
  </div>

  <div class="box-body">
    <div v-if="unavailable.length" class="alert alert-warning">
      Data dari @{{ unavailable.join(', ') }} belum bisa diambil, jadi cabangnya tidak tampil di sini.
    </div>
    <div v-if="alert.message" class="alert" :class="alert.success ? 'alert-success' : 'alert-danger'">
      <button type="button" class="close" @click="alert.message = ''">&times;</button>
      @{{ alert.message }}
    </div>

    <div class="checkbox so-restock-filter" v-if="products.length">
      <label><input type="checkbox" v-model="restockOnly"> Hanya yang perlu restock (@{{ restockCount }})</label>
    </div>

    <div class="table-responsive">
      <table class="table table-striped so-product-table">
        <thead>
          <tr>
            <th>No</th>
            <th>Produk</th>
            <th>Jumlah</th>
            <th>Batas Minimal</th>
            <th>Perlu Restock</th>
            <th>Satuan</th>
            <th>Keterangan</th>
            <th>Terakhir Diubah</th>
            <th>Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="!filteredProducts.length" class="text-center">
            <td colspan="9">@{{ emptyText }}</td>
          </tr>
          <tr v-for="(p, i) in filteredProducts" :key="p.id">
            <td class="so-no">@{{ i + 1 }}</td>
            <td class="so-name">@{{ p.product_name }}</td>
            <td data-label="Jumlah" class="so-nowrap">
              <span v-if="p.quantity !== null" class="so-qty">@{{ formatNumber(p.quantity) }}</span>
              <span v-else class="so-qty-empty">Belum dihitung</span>
            </td>
            <td data-label="Batas minimal">@{{ p.min_quantity === null ? '-' : formatNumber(p.min_quantity) }}</td>
            <td data-label="Perlu restock">
              <span v-if="p.restock > 0" class="so-restock">@{{ formatNumber(p.restock) }}</span>
              <template v-else>@{{ p.restock === null ? '-' : 'Cukup' }}</template>
            </td>
            <td data-label="Satuan">@{{ p.unit || '-' }}</td>
            <td data-label="Keterangan" class="so-note">@{{ p.note || '-' }}</td>
            <td data-label="Terakhir diubah" class="so-nowrap">@{{ p.updated_at }}<br><small class="text-muted">@{{ p.updated_by }}</small></td>
            <td class="so-actions">
              <button type="button" class="btn btn-sm btn-primary" @click="openQuantity(p)"><i class="fa fa-pencil"></i> Ubah Jumlah</button>
              <button type="button" class="btn btn-sm btn-default" @click="openHistory(p)"><i class="fa fa-history"></i> Riwayat</button>
              <template v-if="isAdmin">
                <button type="button" class="btn btn-sm btn-warning" @click="openEdit(p)" title="Edit produk" aria-label="Edit produk"><i class="fa fa-cog"></i></button>
                <button type="button" class="btn btn-sm btn-danger" @click="removeProduct(p)" title="Hapus produk" aria-label="Hapus produk"><i class="fa fa-trash"></i></button>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Ubah jumlah -->
  <div class="modal fade" id="modal-so-quantity" tabindex="-1">
    <div class="modal-dialog">
      <form class="modal-content" @submit.prevent="saveQuantity">
        <div class="modal-header">
          <button type="button" class="close" data-dismiss="modal">&times;</button>
          <h4 class="modal-title">Ubah Jumlah: @{{ selected.product_name }}</h4>
        </div>
        <div class="modal-body">
          <p>Jumlah saat ini: <strong>@{{ selected.quantity === null ? 'Belum dihitung' : formatNumber(selected.quantity) }} @{{ selected.unit }}</strong></p>
          <div class="form-group">
            <div class="radio"><label><input type="radio" value="hitung" v-model="quantityForm.type"> Hitung ulang: jumlah diganti dengan hasil hitung</label></div>
            <div class="radio"><label><input type="radio" value="tambah" v-model="quantityForm.type"> Tambah barang: jumlah ditambahkan ke stok saat ini</label></div>
          </div>
          <div class="form-group">
            <label for="so-quantity">@{{ quantityForm.type === 'tambah' ? 'Jumlah yang ditambah' : 'Hasil hitung' }}</label>
            <input id="so-quantity" type="text" class="form-control" v-model="quantityForm.quantity" placeholder="Contoh: 38 atau 1/4" autocomplete="off">
          </div>
          <div class="form-group">
            <label for="so-note">Keterangan</label>
            <input id="so-note" type="text" class="form-control" v-model="quantityForm.note" maxlength="191" placeholder="Contoh: exp">
          </div>
          <p v-if="formError" class="text-danger">@{{ formError }}</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-default" data-dismiss="modal">Batal</button>
          <button type="submit" class="btn btn-primary" :disabled="saving">@{{ saving ? 'Menyimpan...' : 'Simpan' }}</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Riwayat -->
  <div class="modal fade" id="modal-so-history" tabindex="-1">
    <div class="modal-dialog modal-lg">
      <div class="modal-content">
        <div class="modal-header">
          <button type="button" class="close" data-dismiss="modal">&times;</button>
          <h4 class="modal-title">Riwayat: @{{ selected.product_name }}</h4>
        </div>
        <div class="modal-body">
          <div class="table-responsive">
            <table class="table table-striped text-nowrap so-history-table">
              <thead>
                <tr>
                  <th>Tanggal</th>
                  <th>Oleh</th>
                  <th>Jenis</th>
                  <th>Perubahan</th>
                  <th>Stok</th>
                  <th>Keterangan</th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="!histories.length" class="text-center">
                  <td colspan="6">@{{ historyText }}</td>
                </tr>
                <tr v-for="h in histories" :key="h.id">
                  <td data-label="Tanggal">@{{ h.date }}</td>
                  <td data-label="Oleh">@{{ h.user_name }}</td>
                  <td data-label="Jenis">@{{ h.type }}</td>
                  <td data-label="Perubahan" :class="{ 'so-plus': h.change > 0, 'so-minus': h.change < 0 }">@{{ h.change > 0 ? '+' : '' }}@{{ formatNumber(h.change) }}</td>
                  <td data-label="Stok">@{{ h.before === null ? '-' : formatNumber(h.before) }} &rarr; @{{ formatNumber(h.after) }}</td>
                  <td data-label="Keterangan">@{{ h.note || '-' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p v-if="historyTotal > histories.length && histories.length" class="text-muted">
            Menampilkan @{{ histories.length }} perubahan terbaru dari @{{ historyTotal }}. Riwayat lengkap per bulan ada di Excel.
          </p>
        </div>
      </div>
    </div>
  </div>

  <template v-if="isAdmin">
    <!-- Tambah produk -->
    <div class="modal fade" id="modal-so-add" tabindex="-1" data-backdrop="static">
      <div class="modal-dialog modal-lg">
        <form class="modal-content" @submit.prevent="saveProducts">
          <div class="modal-header">
            <button type="button" class="close" data-dismiss="modal">&times;</button>
            <h4 class="modal-title">Tambah Produk</h4>
          </div>
          <div class="modal-body">
            <div class="form-group">
              <label>Cabang</label>
              <a href="#" class="pull-right" @click.prevent="toggleAllBranches">@{{ addForm.branch_keys.length === branches.length ? 'Kosongkan' : 'Pilih semua' }}</a>
              <div class="so-branch-list">
                <label v-for="b in branches" :key="b.key">
                  <input type="checkbox" :value="b.key" v-model="addForm.branch_keys"> @{{ b.branch_name }}
                  <small class="text-muted" v-if="branchGroups.length > 1">(@{{ b.source }})</small>
                </label>
              </div>
            </div>

            <div class="form-group">
              <label>Produk</label>
              <a href="#" class="pull-right" @click.prevent="togglePaste">@{{ paste.open ? 'Tutup' : 'Tempel dari Excel' }}</a>
              <div v-if="paste.open" class="so-paste">
                <p class="text-muted">Salin baris di Excel dengan urutan kolom: Nama Produk, Satuan, Jumlah, Batas Minimal, Keterangan. Cukup nama produk saja juga bisa.</p>
                <textarea id="so-paste" class="form-control" rows="6" v-model="paste.text" placeholder="Tempel di sini" aria-label="Tempel daftar produk dari Excel"></textarea>
                <button type="button" class="btn btn-sm btn-info" @click="applyPaste" :disabled="!paste.text.trim()">Masukkan ke daftar</button>
              </div>
              <p v-if="paste.message" class="text-success">@{{ paste.message }}</p>
              <div class="table-responsive">
                <table class="table so-add-table">
                  <thead>
                    <tr><th>Nama Produk</th><th style="width:120px">Satuan</th><th style="width:110px">Jumlah Awal</th><th style="width:120px">Batas Minimal</th><th style="width:160px">Keterangan</th><th style="width:40px"></th></tr>
                  </thead>
                  <tbody>
                    <tr v-for="(row, i) in addForm.products" :key="i" class="so-product-row">
                      <td data-label="Nama Produk" class="so-wide"><input type="text" class="form-control" v-model="row.product_name" maxlength="150" aria-label="Nama produk"></td>
                      <td data-label="Satuan"><input type="text" class="form-control" v-model="row.unit" maxlength="30" placeholder="box, botol" aria-label="Satuan"></td>
                      <td data-label="Jumlah Awal"><input type="text" class="form-control" v-model="row.quantity" placeholder="Opsional" aria-label="Jumlah awal"></td>
                      <td data-label="Batas Minimal"><input type="text" class="form-control" v-model="row.min_quantity" placeholder="Opsional" aria-label="Batas minimal"></td>
                      <td data-label="Keterangan" class="so-wide"><input type="text" class="form-control" v-model="row.note" maxlength="191" placeholder="Opsional" aria-label="Keterangan"></td>
                      <td class="so-remove"><button type="button" class="btn btn-default" @click="addForm.products.splice(i, 1)" :disabled="addForm.products.length === 1" aria-label="Hapus baris"><i class="fa fa-times"></i></button></td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <button type="button" class="btn btn-sm btn-default" @click="addForm.products.push(newRow())"><i class="fa fa-plus"></i> Tambah baris</button>
            </div>
            <p v-if="formError" class="text-danger">@{{ formError }}</p>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-default" data-dismiss="modal">Batal</button>
            <button type="submit" class="btn btn-primary" :disabled="saving">@{{ saving ? 'Menyimpan...' : 'Simpan' }}</button>
          </div>
        </form>
      </div>
    </div>

    <!-- Edit produk -->
    <div class="modal fade" id="modal-so-edit" tabindex="-1">
      <div class="modal-dialog">
        <form class="modal-content" @submit.prevent="saveEdit">
          <div class="modal-header">
            <button type="button" class="close" data-dismiss="modal">&times;</button>
            <h4 class="modal-title">Edit Produk</h4>
          </div>
          <div class="modal-body">
            <div class="form-group">
              <label for="so-edit-name">Nama Produk</label>
              <input id="so-edit-name" type="text" class="form-control" v-model="editForm.product_name" maxlength="150">
            </div>
            <div class="form-group">
              <label for="so-edit-unit">Satuan</label>
              <input id="so-edit-unit" type="text" class="form-control" v-model="editForm.unit" maxlength="30">
            </div>
            <div class="form-group">
              <label for="so-edit-min">Batas Minimal Stok</label>
              <input id="so-edit-min" type="text" class="form-control" v-model="editForm.min_quantity" placeholder="Contoh: 5" autocomplete="off">
              <p class="help-block">Kalau jumlah stok di bawah angka ini, selisihnya tampil di kolom Perlu Restock. Kosongkan kalau tidak perlu.</p>
            </div>
            <p v-if="formError" class="text-danger">@{{ formError }}</p>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-default" data-dismiss="modal">Batal</button>
            <button type="submit" class="btn btn-primary" :disabled="saving">@{{ saving ? 'Menyimpan...' : 'Simpan' }}</button>
          </div>
        </form>
      </div>
    </div>
  </template>
</div>
@endsection

@section('vue-content')
<script src="{{ asset('main/js/stock-opname/stock-opname-vue.js') }}?v={{ filemtime(public_path('main/js/stock-opname/stock-opname-vue.js')) }}"></script>
@endsection
