// Daftar produk dari template rekap WhatsApp: [nama, satuan]
const STOCK_OPNAME_TEMPLATE = [
  ['F3/Tricat'], ['F4'], ['Tetracat (biru)'], ['Felv (hijau)'], ['Diluent MSD'], ['5L'], ['DHPPi'],
  ['Rabies', 'botol'], ['Bordetella'],
  ['Tetes kutu fipronil'], ['Tetes kutu fluralaner'], ['Tetes kutu imidacloprid'], ['Tetes kutu selamectin', 'box'],
  ['Teskit FIP'], ['Teskit FIV'], ['Teskit FPV'], ['Teskit CPV'], ['Teskit FHV/FCV'],
  ['Ketamin'], ['Xyla'],
  ['Obat cacing'], ['Vetauro'], ['Samylin/sylbine/samevet/livermarin', 'box'], ['Azodyl/rinonadyl'],
  ['Molnupiravir'], ['Yohimbine'], ['Kateter'], ['Benang PGA', 'box'],
];

new Vue({
  el: '#stock-opname-app',
  data: {
    role: '',
    baseUrl: '',
    branches: [],
    unavailable: [],
    branchKey: '',
    products: [],
    keyword: '',
    loading: true,
    saving: false,
    downloading: false,
    exportScope: 'current',
    month: '',
    monthOptions: [],
    selected: { product_name: '', quantity: null, unit: '' },
    quantityForm: { type: 'hitung', quantity: '', note: '' },
    addForm: { branch_keys: [], products: [] },
    editForm: { product_name: '', unit: '' },
    formError: '',
    histories: [],
    historyTotal: 0,
    historyText: '',
    alert: { success: true, message: '' },
  },
  computed: {
    isAdmin() {
      return this.role === 'admin';
    },
    branchGroups() {
      const groups = [];
      this.branches.forEach(b => {
        let group = groups.find(g => g.source === b.source);
        if (!group) {
          group = { source: b.source, branches: [] };
          groups.push(group);
        }
        group.branches.push(b);
      });
      return groups;
    },
    filteredProducts() {
      const keyword = this.keyword.trim().toLowerCase();
      return this.products.filter(p => p.product_name.toLowerCase().includes(keyword));
    },
    emptyText() {
      if (this.loading) return 'Memuat data...';
      if (!this.branches.length) return 'Akun Anda belum terhubung ke cabang aktif.';
      if (this.products.length) return 'Produk tidak ditemukan.';
      return this.isAdmin ? 'Belum ada produk. Klik "Tambah Produk" untuk mulai.' : 'Belum ada produk. Hubungi admin untuk menambahkan produk.';
    },
  },
  created() {
    const stored = localStorage.getItem('vet-clinic');
    if (!stored) return; // master.js mengarahkan ke halaman masuk

    const auth = JSON.parse(stored);
    this.role = auth.role.toLowerCase();
    if (!['admin', 'dokter', 'resepsionis'].includes(this.role)) return; // master.js mengarahkan ke unauthorized

    this.baseUrl = document.querySelector('.baseUrl').value;
    this.http = axios.create({
      baseURL: this.baseUrl + '/api/stock-opname',
      headers: { Authorization: 'Bearer ' + auth.token },
    });
    this.http.interceptors.response.use(res => res, err => {
      if (err.response && err.response.status === 401) {
        localStorage.removeItem('vet-clinic');
        location.href = this.baseUrl + '/masuk';
      }
      return Promise.reject(err);
    });

    this.buildMonths();
    this.loadBranches();
  },
  methods: {
    // 24 bulan terakhir, terbaru di atas
    buildMonths() {
      const now = new Date();
      for (let i = 0; i < 24; i++) {
        const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
        this.monthOptions.push({
          value: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`,
          label: d.toLocaleDateString('id-ID', { month: 'long', year: 'numeric' }),
        });
      }
      this.month = this.monthOptions[0].value;
    },
    loadBranches() {
      this.http.get('/cabang').then(res => {
        this.branches = res.data.branches;
        this.unavailable = res.data.unavailable;
        if (this.branches.length) {
          this.branchKey = this.branches[0].key;
          this.loadProducts();
        } else {
          this.loading = false;
        }
      }).catch(err => {
        this.loading = false;
        this.showAlert(false, this.errorText(err, 'Gagal memuat daftar cabang.'));
      });
    },
    loadProducts() {
      const key = this.branchKey;
      this.loading = true;
      this.products = [];
      this.http.get('', { params: { branch_key: key } }).then(res => {
        if (key === this.branchKey) this.products = res.data; // abaikan jawaban cabang sebelumnya
      }).catch(err => {
        this.showAlert(false, this.errorText(err, 'Gagal memuat produk.'));
      }).finally(() => {
        if (key === this.branchKey) this.loading = false;
      });
    },

    openQuantity(product) {
      this.selected = product;
      this.quantityForm = { type: 'hitung', quantity: '', note: product.note || '' };
      this.openModal('#modal-so-quantity');
    },
    saveQuantity() {
      this.submit(this.http.put('/jumlah', { branch_key: this.branchKey, id: this.selected.id, ...this.quantityForm }), '#modal-so-quantity');
    },

    openHistory(product) {
      this.selected = product;
      this.histories = [];
      this.historyTotal = 0;
      this.historyText = 'Memuat data...';
      this.openModal('#modal-so-history');
      this.http.get('/riwayat', { params: { branch_key: this.branchKey, id: product.id } }).then(res => {
        if (this.selected.id !== product.id) return;
        this.histories = res.data.data;
        this.historyTotal = res.data.total;
        this.historyText = 'Belum ada riwayat.';
      }).catch(err => {
        this.historyText = this.errorText(err, 'Gagal memuat riwayat.');
      });
    },

    newRow() {
      return { product_name: '', unit: '', quantity: '', note: '' };
    },
    openAdd() {
      this.addForm = { branch_keys: this.branchKey ? [this.branchKey] : [], products: [this.newRow()] };
      this.openModal('#modal-so-add');
    },
    toggleAllBranches() {
      const all = this.addForm.branch_keys.length === this.branches.length;
      this.addForm.branch_keys = all ? [] : this.branches.map(b => b.key);
    },
    fillTemplate() {
      const filled = this.addForm.products.filter(p => p.product_name.trim());
      const names = filled.map(p => p.product_name.trim().toLowerCase());
      const rows = STOCK_OPNAME_TEMPLATE
        .filter(([name]) => !names.includes(name.toLowerCase()))
        .map(([name, unit]) => ({ ...this.newRow(), product_name: name, unit: unit || '' }));
      this.addForm.products = filled.concat(rows);
    },
    saveProducts() {
      const products = this.addForm.products.filter(p => p.product_name.trim() || p.unit || p.quantity || p.note);
      if (!this.addForm.branch_keys.length) { this.formError = 'Pilih minimal satu cabang.'; return; }
      if (!products.length) { this.formError = 'Isi minimal satu nama produk.'; return; }
      this.submit(this.http.post('', { branch_keys: this.addForm.branch_keys, products }), '#modal-so-add');
    },

    openEdit(product) {
      this.selected = product;
      this.editForm = { product_name: product.product_name, unit: product.unit || '' };
      this.openModal('#modal-so-edit');
    },
    saveEdit() {
      this.submit(this.http.put('', { branch_key: this.branchKey, id: this.selected.id, ...this.editForm }), '#modal-so-edit');
    },
    removeProduct(product) {
      if (!confirm(`Hapus produk "${product.product_name}" dari cabang ini?`)) return;
      this.http.delete('', { params: { branch_key: this.branchKey, id: product.id } }).then(res => {
        this.showAlert(true, res.data.message);
        this.loadProducts();
      }).catch(err => this.showAlert(false, this.errorText(err, 'Gagal menghapus produk.')));
    },

    downloadExcel() {
      const all = this.isAdmin && this.exportScope === 'all';
      this.downloading = true;
      this.http.get('/generate-excel', {
        params: { branch_key: all ? 'all' : this.branchKey, month: this.month },
        responseType: 'blob',
      }).then(res => {
        const match = /filename="?([^";]+)"?/.exec(res.headers['content-disposition'] || '');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(res.data);
        link.download = match ? match[1] : `Stock Opname ${this.month}.xlsx`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(link.href);
      }).catch(async err => {
        // Pesan error ikut terbungkus blob karena responseType di atas
        let message = 'Gagal membuat Excel.';
        try { message = JSON.parse(await err.response.data.text()).message || message; } catch (e) { /* bukan JSON */ }
        this.showAlert(false, message);
      }).finally(() => { this.downloading = false; });
    },

    submit(request, modal) {
      this.saving = true;
      this.formError = '';
      request.then(res => {
        $(modal).modal('hide');
        this.showAlert(true, res.data.message);
        this.loadProducts();
      }).catch(err => {
        this.formError = this.errorText(err, 'Gagal menyimpan. Silakan coba lagi.');
      }).finally(() => { this.saving = false; });
    },
    openModal(selector) {
      this.formError = '';
      $(selector).modal('show');
    },
    showAlert(success, message) {
      this.alert = { success, message };
    },
    errorText(err, fallback) {
      return (err.response && err.response.data && err.response.data.message) || fallback;
    },
    formatNumber(value) {
      return Number(value).toLocaleString('id-ID', { maximumFractionDigits: 3 });
    },
  },
});
