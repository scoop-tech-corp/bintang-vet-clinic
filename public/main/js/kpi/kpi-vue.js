new Vue({
  el: '#kpi-app',
  data: {
    baseUrl: '',
    tab: 'nilai',
    alert: { success: true, message: '' },
    unavailable: [],

    month: '',
    monthOptions: [],
    branch: '',
    keyword: '',
    loading: true,
    downloading: false,
    showRules: false,
    doctors: [],
    labels: {},
    minPatients: 0,
    uncategorized: 0,

    selected: {},
    visits: [],
    detailFilter: 'periksa',
    detailText: '',

    categories: {},
    groups: [],
    groupsMonth: '',
    groupsLoading: false,
    groupKeyword: '',
    groupFilter: 'semua',
    checked: [],
    bulkCategory: '',
    saving: false,
    isScoreOutdated: false,
  },
  computed: {
    monthLabel() {
      return (this.monthOptions.find(m => m.value === this.month) || {}).label;
    },
    branchOptions() {
      return [...new Set(this.doctors.map(d => d.branch_name))].sort();
    },
    filteredDoctors() {
      const keyword = this.keyword.trim().toLowerCase();
      return this.doctors.filter(d => (!this.branch || d.branch_name === this.branch) && d.name.toLowerCase().includes(keyword));
    },
    emptyDoctors() {
      if (this.loading) return 'Memuat data...';
      return this.doctors.length ? 'Dokter tidak ditemukan.' : 'Belum ada hasil pemeriksaan di bulan ini.';
    },
    filteredVisits() {
      return this.visits.filter(v => (v.type || '') === this.detailFilter);
    },
    filteredGroups() {
      const keyword = this.groupKeyword.trim().toLowerCase();
      return this.groups.filter(g => (this.groupFilter === 'semua' || (g.category || '') === this.groupFilter) && g.name.toLowerCase().includes(keyword));
    },
    emptyGroups() {
      if (this.groupsLoading) return 'Memuat data...';
      return this.groupFilter === '' && !this.groupKeyword ? 'Semua kelompok obat sudah punya kategori.' : 'Kelompok obat tidak ditemukan.';
    },
    allChecked() {
      return this.filteredGroups.length > 0 && this.filteredGroups.every(g => this.checked.includes(g.name));
    },
  },
  watch: {
    // Yang tidak terlihat jangan sampai ikut tersimpan
    groupKeyword() { this.checked = []; },
    groupFilter() { this.checked = []; },
  },
  created() {
    const stored = localStorage.getItem('vet-clinic');
    if (!stored) return; // master.js mengarahkan ke halaman masuk

    const auth = JSON.parse(stored);
    if (auth.role.toLowerCase() !== 'admin') return; // master.js mengarahkan ke unauthorized

    this.baseUrl = document.querySelector('.baseUrl').value;
    this.http = axios.create({
      baseURL: this.baseUrl + '/api/kpi',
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
    this.loadDoctors();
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
    openTab(tab) {
      this.tab = tab;
      this.alert.message = '';
      if (tab === 'kategori' && this.groupsMonth !== this.month) this.loadGroups();
      if (tab === 'nilai' && this.isScoreOutdated) this.loadDoctors();
    },

    loadDoctors() {
      const month = this.month;
      this.loading = true;
      this.isScoreOutdated = false;
      this.doctors = [];
      this.uncategorized = 0;
      this.http.get('', { params: { month } }).then(res => {
        if (month !== this.month) return; // abaikan jawaban bulan sebelumnya
        this.labels = res.data.labels;
        this.minPatients = res.data.min_patients;
        this.doctors = res.data.doctors;
        this.unavailable = res.data.unavailable;
        this.uncategorized = res.data.uncategorized;
        if (!this.branchOptions.includes(this.branch)) this.branch = '';
      }).catch(err => {
        this.showAlert(false, this.errorText(err, 'Gagal memuat penilaian.'));
      }).finally(() => {
        if (month === this.month) this.loading = false;
      });
    },
    percent(value, digits = 0) {
      if (value === null) return '-';
      return (value * 100).toLocaleString('id-ID', { minimumFractionDigits: digits, maximumFractionDigits: digits }) + '%';
    },
    notRatedReason(doctor) {
      const short = [];
      if (doctor.patients.periksa < this.minPatients) short.push(`periksa ${doctor.patients.periksa}`);
      if (doctor.patients.sehat < this.minPatients) short.push(`sehat ${doctor.patients.sehat}`);
      return `Belum dinilai, pasien ${short.join(' dan ')} (minimal ${this.minPatients})`;
    },

    openDetail(doctor) {
      this.selected = doctor;
      this.visits = [];
      this.detailFilter = 'periksa';
      this.detailText = 'Memuat data...';
      $('#modal-kpi-detail').modal('show');
      this.http.get('/detail', { params: { month: this.month, key: doctor.key } }).then(res => {
        if (this.selected.key !== doctor.key) return;
        this.visits = res.data;
        this.detailText = 'Tidak ada pasien di kelompok ini.';
      }).catch(err => {
        this.detailText = this.errorText(err, 'Gagal memuat rincian.');
      });
    },
    countType(type) {
      return this.visits.filter(v => v.type === type).length;
    },
    scoresOf(type) {
      return type === 'sehat' ? ['preventif'] : Object.keys(this.labels).filter(score => score !== 'preventif');
    },

    fillCategories() {
      this.groupFilter = '';
      this.groupKeyword = '';
      this.openTab('kategori');
    },
    loadGroups() {
      const month = this.month;
      this.groupsLoading = true;
      this.groups = [];
      this.checked = [];
      this.http.get('/kategori', { params: { month } }).then(res => {
        this.categories = res.data.categories;
        this.groups = res.data.groups;
        this.unavailable = res.data.unavailable;
        this.groupsMonth = month;
      }).catch(err => {
        this.showAlert(false, this.errorText(err, 'Gagal memuat kelompok obat.'));
      }).finally(() => { this.groupsLoading = false; });
    },
    countCategory(category) {
      return this.groups.filter(g => g.category === category).length;
    },
    toggleAll() {
      this.checked = this.allChecked ? [] : this.filteredGroups.map(g => g.name);
    },
    saveOne(group, event) {
      const select = event.target;
      this.saveCategory([group.name], select.value || null).catch(() => { select.value = group.category || ''; });
    },
    saveBulk() {
      this.saveCategory(this.checked, this.bulkCategory).then(() => { this.bulkCategory = ''; }).catch(() => {});
    },
    saveCategory(names, category) {
      this.saving = true;
      return this.http.put('/kategori', { names, category }).then(res => {
        this.groups.forEach(g => { if (names.includes(g.name)) g.category = category; });
        this.checked = this.checked.filter(name => !names.includes(name));
        this.isScoreOutdated = true;
        this.showAlert(true, res.data.message);
      }).catch(err => {
        this.showAlert(false, this.errorText(err, 'Gagal menyimpan kategori.'));
        throw err;
      }).finally(() => { this.saving = false; });
    },

    downloadExcel() {
      this.downloading = true;
      this.http.get('/generate-excel', { params: { month: this.month }, responseType: 'blob' }).then(res => {
        const url = URL.createObjectURL(res.data);
        const a = document.createElement('a');
        a.href = url;
        a.download = `KPI Dokter ${this.monthLabel}.xlsx`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
      }).catch(() => {
        this.showAlert(false, 'Gagal mengunduh Excel. Silakan coba lagi.');
      }).finally(() => { this.downloading = false; });
    },

    showAlert(success, message) {
      const alert = this.alert = { success, message };
      if (success) setTimeout(() => { alert.message = ''; }, 4000);
    },
    errorText(err, fallback) {
      const data = err.response && err.response.data;
      return (data && data.errors && data.errors[0]) || fallback;
    },
  },
});
