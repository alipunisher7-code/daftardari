(() => {
  'use strict';

  const LS_ACCOUNTS = 'ledger.accounts.v1';
  const LS_TX = 'ledger.transactions.v1';
  const LS_CATS = 'ledger.categories.v1';
  const LS_PIN = 'ledger.pinhash.v1';

  const DEFAULT_INCOME_CATS = ['حقوق', 'سود', 'هدیه', 'فروش', 'سایر درآمد'];
  const DEFAULT_EXPENSE_CATS = ['خرید', 'قبض', 'حمل و نقل', 'درمان', 'تفریح', 'اجاره', 'سایر هزینه'];
  const JALALI_MONTHS = ['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'];

  // ---------- generic helpers ----------
  const uid = () => Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
  const pad = (n, len) => String(n).padStart(len, '0');

  function load(key, fallback) {
    try {
      const raw = localStorage.getItem(key);
      return raw ? JSON.parse(raw) : fallback;
    } catch (e) { return fallback; }
  }
  function save(key, value) { localStorage.setItem(key, JSON.stringify(value)); }

  let accounts = load(LS_ACCOUNTS, []);
  let transactions = load(LS_TX, []);
  let categories = load(LS_CATS, { income: DEFAULT_INCOME_CATS, expense: DEFAULT_EXPENSE_CATS });

  function persist() {
    save(LS_ACCOUNTS, accounts);
    save(LS_TX, transactions);
    save(LS_CATS, categories);
  }

  // ---------- digit / number formatting ----------
  function toPersianDigits(s) { return String(s).replace(/[0-9]/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]); }
  function toEnglishDigits(str) { return String(str).replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)); }
  function toman(n) { return toPersianDigits(Math.round(n || 0).toLocaleString('en-US')); }

  function attachAmountFormatting(input) {
    input.addEventListener('input', () => {
      const cursorFromEnd = input.value.length - input.selectionStart;
      let raw = toEnglishDigits(input.value).replace(/[^\d]/g, '');
      raw = raw.replace(/^0+(?=\d)/, '');
      const formatted = raw ? Number(raw).toLocaleString('en-US') : '';
      input.value = formatted;
      const pos = Math.max(0, input.value.length - cursorFromEnd);
      input.setSelectionRange(pos, pos);
    });
  }
  function getAmountValue(input) {
    return Number(toEnglishDigits(input.value).replace(/[^\d]/g, '')) || 0;
  }
  function setAmountValue(input, n) {
    input.value = n ? Number(n).toLocaleString('en-US') : '';
  }

  // ---------- Jalali calendar utilities ----------
  // Accurate Gregorian -> Jalali conversion (well-known compact algorithm)
  function g2j(gy, gm, gd) {
    const g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    const gy2 = (gm > 2) ? (gy + 1) : gy;
    let days = 355666 + (365 * gy) + Math.floor((gy2 + 3) / 4) - Math.floor((gy2 + 99) / 100) + Math.floor((gy2 + 399) / 400) + gd + g_d_m[gm - 1];
    let jy = -1595 + (33 * Math.floor(days / 12053));
    days %= 12053;
    jy += 4 * Math.floor(days / 1461);
    days %= 1461;
    if (days > 365) {
      jy += Math.floor((days - 1) / 365);
      days = (days - 1) % 365;
    }
    let jm, jd;
    if (days < 186) {
      jm = 1 + Math.floor(days / 31);
      jd = 1 + (days % 31);
    } else {
      jm = 7 + Math.floor((days - 186) / 30);
      jd = 1 + ((days - 186) % 30);
    }
    return [jy, jm, jd];
  }

  function isJalaliLeap(jy) {
    const r = ((jy % 33) + 33) % 33;
    return [1, 5, 9, 13, 17, 22, 26, 30].includes(r);
  }
  function jalaliMonthLength(jy, jm) {
    if (jm <= 6) return 31;
    if (jm <= 11) return 30;
    return isJalaliLeap(jy) ? 30 : 29;
  }
  function getTodayJalali() {
    const now = new Date();
    return g2j(now.getFullYear(), now.getMonth() + 1, now.getDate());
  }
  function formatJalaliStr(jy, jm, jd) { return `${pad(jy, 4)}-${pad(jm, 2)}-${pad(jd, 2)}`; }
  function parseJalaliStr(s) {
    const [jy, jm, jd] = String(s).split('-').map(Number);
    return { jy, jm, jd };
  }
  function todayJalaliStr() { const [jy, jm, jd] = getTodayJalali(); return formatJalaliStr(jy, jm, jd); }
  function thisMonthKey() { const [jy, jm] = getTodayJalali(); return `${pad(jy, 4)}-${pad(jm, 2)}`; }
  function monthKey(dateStr) { return dateStr.slice(0, 7); }
  function persianDate(dateStr) {
    if (!dateStr) return '';
    const { jy, jm, jd } = parseJalaliStr(dateStr);
    if (!jy || !jm || !jd) return dateStr;
    return `${toPersianDigits(jd)} ${JALALI_MONTHS[jm - 1]} ${toPersianDigits(jy)}`;
  }

  // ---------- Jalali date <select> builders ----------
  function buildYearOptions(sel, centerJy, before = 6, after = 2) {
    sel.innerHTML = '';
    for (let y = centerJy - before; y <= centerJy + after; y++) {
      const o = document.createElement('option');
      o.value = y; o.textContent = toPersianDigits(y);
      sel.appendChild(o);
    }
  }
  function buildMonthOptions(sel, includeAll) {
    sel.innerHTML = '';
    if (includeAll) {
      const o = document.createElement('option');
      o.value = 'all'; o.textContent = 'همهٔ ماه‌ها';
      sel.appendChild(o);
    }
    JALALI_MONTHS.forEach((name, i) => {
      const o = document.createElement('option');
      o.value = i + 1; o.textContent = name;
      sel.appendChild(o);
    });
  }
  function buildDayOptions(sel, jy, jm, selectedDay) {
    sel.innerHTML = '';
    const len = jalaliMonthLength(jy, jm) || 31;
    for (let d = 1; d <= len; d++) {
      const o = document.createElement('option');
      o.value = d; o.textContent = toPersianDigits(d);
      sel.appendChild(o);
    }
    sel.value = Math.min(selectedDay || 1, len);
  }
  function setDateSelectValues(ySel, mSel, dSel, jy, jm, jd) {
    buildYearOptions(ySel, jy);
    ySel.value = jy;
    buildMonthOptions(mSel, false);
    mSel.value = jm;
    buildDayOptions(dSel, jy, jm, jd);
  }
  function attachDateGroupEvents(ySel, mSel, dSel) {
    const rebuild = () => buildDayOptions(dSel, Number(ySel.value), Number(mSel.value), Number(dSel.value) || 1);
    ySel.addEventListener('change', rebuild);
    mSel.addEventListener('change', rebuild);
  }
  function buildMonthYearFilterSelects(monthSel, yearSel, includeAllMonth) {
    buildMonthOptions(monthSel, includeAllMonth);
    const [jy, jm] = getTodayJalali();
    buildYearOptions(yearSel, jy, 6, 1);
    monthSel.value = includeAllMonth ? 'all' : jm;
    yearSel.value = jy;
  }

  // ---------- account balances ----------
  function accountBalance(accId) {
    const acc = accounts.find(a => a.id === accId);
    if (!acc) return 0;
    let bal = Number(acc.initialBalance) || 0;
    for (const t of transactions) {
      if (t.accountId !== accId) continue;
      bal += t.type === 'income' ? Number(t.amount) : -Number(t.amount);
    }
    return bal;
  }
  function totalBalance() { return accounts.reduce((sum, a) => sum + accountBalance(a.id), 0); }

  // Balance available for a NEW expense on this account, undoing the effect of the
  // transaction currently being edited (if any) so editing an existing expense
  // doesn't double-count it against itself.
  function availableBalance(accId, excludeTxId) {
    let bal = accountBalance(accId);
    if (excludeTxId) {
      const orig = transactions.find(t => t.id === excludeTxId);
      if (orig && orig.accountId === accId) {
        bal += orig.type === 'income' ? -Number(orig.amount) : Number(orig.amount);
      }
    }
    return bal;
  }

  // ---------- toast ----------
  let toastTimer = null;
  function toast(msg) {
    const el = document.getElementById('toast');
    el.textContent = msg;
    el.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.classList.remove('show'), 2200);
  }

  function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  // ================= PIN LOCK =================
  async function sha256Hex(str) {
    if (window.crypto && crypto.subtle) {
      try {
        const enc = new TextEncoder().encode(str);
        const buf = await crypto.subtle.digest('SHA-256', enc);
        return [...new Uint8Array(buf)].map(b => b.toString(16).padStart(2, '0')).join('');
      } catch (e) { /* fall through */ }
    }
    let h = 0;
    for (let i = 0; i < str.length; i++) h = (h * 31 + str.charCodeAt(i)) >>> 0;
    return 'fb' + h.toString(16);
  }

  let pinMode = null; // 'setup1' | 'setup2' | 'unlock'
  let pendingFirstPin = null;

  const lockScreen = document.getElementById('lockScreen');
  const lockTitle = document.getElementById('lockTitle');
  const lockSub = document.getElementById('lockSub');
  const pinInput1 = document.getElementById('pinInput1');
  const pinInput2 = document.getElementById('pinInput2');
  const lockError = document.getElementById('lockError');
  const btnPinSubmit = document.getElementById('btnPinSubmit');

  function initLock() {
    const stored = localStorage.getItem(LS_PIN);
    lockScreen.classList.remove('hidden');
    pinInput1.classList.remove('hidden');
    pinInput2.classList.add('hidden');
    pinInput1.value = ''; pinInput2.value = '';
    lockError.classList.add('hidden');
    if (!stored) {
      pinMode = 'setup1';
      lockTitle.textContent = 'یک پین برای برنامه انتخاب کن';
      lockSub.textContent = '۴ تا ۶ رقم — برای محافظت از اطلاعاتت';
      btnPinSubmit.textContent = 'ادامه';
    } else {
      pinMode = 'unlock';
      lockTitle.textContent = 'ورود به دفترداری';
      lockSub.textContent = 'پین خود را وارد کن';
      btnPinSubmit.textContent = 'ورود';
    }
    setTimeout(() => pinInput1.focus(), 60);
  }

  async function handlePinSubmit() {
    lockError.classList.add('hidden');
    if (pinMode === 'setup1') {
      const p1 = toEnglishDigits(pinInput1.value.trim());
      if (p1.length < 4) { lockError.textContent = 'پین باید حداقل ۴ رقم باشد'; lockError.classList.remove('hidden'); return; }
      pendingFirstPin = p1;
      pinMode = 'setup2';
      lockTitle.textContent = 'پین را دوباره وارد کن';
      pinInput1.classList.add('hidden');
      pinInput2.classList.remove('hidden');
      pinInput2.value = '';
      pinInput2.focus();
      btnPinSubmit.textContent = 'تأیید و ذخیره';
      return;
    }
    if (pinMode === 'setup2') {
      const p2 = toEnglishDigits(pinInput2.value.trim());
      if (p2 !== pendingFirstPin) {
        lockError.textContent = 'دو پین یکسان نیستند، دوباره تلاش کن';
        lockError.classList.remove('hidden');
        pendingFirstPin = null;
        pinMode = 'setup1';
        pinInput1.classList.remove('hidden');
        pinInput1.value = '';
        pinInput2.classList.add('hidden');
        lockTitle.textContent = 'یک پین برای برنامه انتخاب کن';
        btnPinSubmit.textContent = 'ادامه';
        pinInput1.focus();
        return;
      }
      localStorage.setItem(LS_PIN, await sha256Hex(p2));
      lockScreen.classList.add('hidden');
      return;
    }
    if (pinMode === 'unlock') {
      const p1 = toEnglishDigits(pinInput1.value.trim());
      const hash = await sha256Hex(p1);
      if (hash === localStorage.getItem(LS_PIN)) {
        lockScreen.classList.add('hidden');
      } else {
        lockError.textContent = 'پین اشتباه است';
        lockError.classList.remove('hidden');
        pinInput1.value = '';
        pinInput1.focus();
      }
    }
  }
  btnPinSubmit.addEventListener('click', handlePinSubmit);
  [pinInput1, pinInput2].forEach(inp => inp.addEventListener('keydown', e => { if (e.key === 'Enter') handlePinSubmit(); }));

  // change PIN panel
  const changePinPanel = document.getElementById('changePinPanel');
  document.getElementById('btnOpenChangePin').addEventListener('click', () => {
    changePinPanel.classList.toggle('hidden');
  });
  document.getElementById('btnSaveNewPin').addEventListener('click', async () => {
    const cur = toEnglishDigits(document.getElementById('cpCurrent').value.trim());
    const n1 = toEnglishDigits(document.getElementById('cpNew1').value.trim());
    const n2 = toEnglishDigits(document.getElementById('cpNew2').value.trim());
    const err = document.getElementById('cpError');
    err.classList.add('hidden');
    const curHash = await sha256Hex(cur);
    if (curHash !== localStorage.getItem(LS_PIN)) { err.textContent = 'پین فعلی اشتباه است'; err.classList.remove('hidden'); return; }
    if (n1.length < 4 || n1 !== n2) { err.textContent = 'پین جدید باید حداقل ۴ رقم و با تکرار یکسان باشد'; err.classList.remove('hidden'); return; }
    localStorage.setItem(LS_PIN, await sha256Hex(n1));
    changePinPanel.classList.add('hidden');
    document.getElementById('cpCurrent').value = '';
    document.getElementById('cpNew1').value = '';
    document.getElementById('cpNew2').value = '';
    toast('پین جدید ذخیره شد');
  });

  // ================= NAVIGATION =================
  const views = ['dashboard', 'accounts', 'transactions', 'reports', 'sms'];
  function navTo(name) {
    views.forEach(v => document.getElementById('view-' + v).classList.toggle('hidden', v !== name));
    document.querySelectorAll('.nav-btn').forEach(btn => btn.classList.toggle('active', btn.dataset.nav === name));
    if (name === 'dashboard') renderDashboard();
    if (name === 'accounts') renderAccounts();
    if (name === 'transactions') renderTransactionsView();
    if (name === 'reports') renderReports();
  }
  document.querySelectorAll('[data-nav]').forEach(el => el.addEventListener('click', () => navTo(el.dataset.nav)));

  // ================= DASHBOARD =================
  function renderDashboard() {
    document.getElementById('totalBalance').textContent = toman(totalBalance());

    const mk = thisMonthKey();
    let inc = 0, exp = 0;
    for (const t of transactions) {
      if (monthKey(t.date) !== mk) continue;
      if (t.type === 'income') inc += Number(t.amount); else exp += Number(t.amount);
    }
    document.getElementById('monthIncome').textContent = toman(inc);
    document.getElementById('monthExpense').textContent = toman(exp);

    const strip = document.getElementById('dashAccounts');
    strip.innerHTML = '';
    if (!accounts.length) {
      strip.innerHTML = '<p class="empty-state" style="min-width:100%">هنوز حسابی نداری. از تب «حساب‌ها» یکی اضافه کن.</p>';
    } else {
      accounts.forEach(a => strip.appendChild(accountCardEl(a)));
    }

    const list = document.getElementById('dashTransactions');
    const recent = [...transactions].sort((a, b) => b.date.localeCompare(a.date) || b.createdAt - a.createdAt).slice(0, 5);
    list.innerHTML = '';
    if (!recent.length) list.innerHTML = '<p class="empty-state">هنوز تراکنشی ثبت نشده.</p>';
    else recent.forEach(t => list.appendChild(txRowEl(t)));
  }

  function accountCardEl(a) {
    const bal = accountBalance(a.id);
    const div = document.createElement('div');
    div.className = 'account-card';
    div.innerHTML = `
      <p class="account-bank">${escapeHtml(a.bankName || 'بدون نام بانک')}</p>
      <p class="account-label">${escapeHtml(a.label)}</p>
      ${a.accountNumber ? `<p class="account-number">${escapeHtml(a.accountNumber)}</p>` : ''}
      <p class="account-balance ${bal < 0 ? 'neg' : ''}">${toman(bal)} ریال</p>
    `;
    div.addEventListener('click', () => openAccountModal(a.id));
    return div;
  }

  function txRowEl(t) {
    const acc = accounts.find(a => a.id === t.accountId);
    const row = document.createElement('div');
    row.className = 'tx-row';
    const sign = t.type === 'income' ? '+' : '−';
    row.innerHTML = `
      <div class="tx-icon ${t.type}">${t.type === 'income' ? '↓' : '↑'}</div>
      <div class="tx-meta">
        <p class="tx-category">${escapeHtml(t.category)}</p>
        <p class="tx-sub">${acc ? escapeHtml(acc.label) : 'بدون حساب'} · ${persianDate(t.date)}${t.note ? ' · ' + escapeHtml(t.note) : ''}</p>
      </div>
      <div class="tx-amount ${t.type}">${sign}${toman(t.amount)}</div>
    `;
    row.addEventListener('click', () => openTxModal(t.id));
    return row;
  }

  // ================= ACCOUNTS =================
  function renderAccounts() {
    const grid = document.getElementById('accountsList');
    const empty = document.getElementById('accountsEmpty');
    grid.innerHTML = '';
    empty.classList.toggle('hidden', accounts.length > 0);
    accounts.forEach(a => grid.appendChild(accountCardEl(a)));
    refreshAccountSelects();
  }

  function refreshAccountSelects() {
    const filterSel = document.getElementById('filterAccount');
    const txSel = document.getElementById('txAccount');
    const smsSel = document.getElementById('smsAccount');
    const currentFilter = filterSel.value;
    filterSel.innerHTML = '<option value="all">همهٔ حساب‌ها</option>' +
      accounts.map(a => `<option value="${a.id}">${escapeHtml(a.label)}</option>`).join('');
    filterSel.value = [...filterSel.options].some(o => o.value === currentFilter) ? currentFilter : 'all';

    const opts = '<option value="">— بدون حساب (شخصی) —</option>' +
      accounts.map(a => `<option value="${a.id}">${escapeHtml(a.label)}</option>`).join('');
    txSel.innerHTML = opts;
    smsSel.innerHTML = opts;
  }

  const accountForm = document.getElementById('accountForm');
  const modalAccount = document.getElementById('modalAccount');
  const accInitialInput = document.getElementById('accInitial');
  attachAmountFormatting(accInitialInput);

  function openAccountModal(id) {
    const isEdit = !!id;
    document.getElementById('accountModalTitle').textContent = isEdit ? 'ویرایش حساب' : 'حساب جدید';
    document.getElementById('btnDeleteAccount').classList.toggle('hidden', !isEdit);
    if (isEdit) {
      const a = accounts.find(x => x.id === id);
      document.getElementById('accId').value = a.id;
      document.getElementById('accLabel').value = a.label;
      document.getElementById('accBank').value = a.bankName || '';
      document.getElementById('accNumber').value = a.accountNumber || '';
      setAmountValue(accInitialInput, a.initialBalance);
      document.getElementById('accNote').value = a.note || '';
    } else {
      accountForm.reset();
      document.getElementById('accId').value = '';
      setAmountValue(accInitialInput, 0);
    }
    showModal(modalAccount);
  }
  document.getElementById('btnAddAccount').addEventListener('click', () => openAccountModal(null));

  accountForm.addEventListener('submit', (e) => {
    e.preventDefault();
    const id = document.getElementById('accId').value;
    const data = {
      label: document.getElementById('accLabel').value.trim(),
      bankName: document.getElementById('accBank').value.trim(),
      accountNumber: toEnglishDigits(document.getElementById('accNumber').value.trim()),
      initialBalance: getAmountValue(accInitialInput),
      note: document.getElementById('accNote').value.trim(),
    };
    if (!data.label) return;
    if (id) {
      Object.assign(accounts.find(a => a.id === id), data);
      toast('حساب به‌روزرسانی شد');
    } else {
      accounts.push({ id: uid(), createdAt: Date.now(), ...data });
      toast('حساب اضافه شد');
    }
    persist();
    closeModal(modalAccount);
    renderAccounts();
    renderDashboard();
  });

  document.getElementById('btnDeleteAccount').addEventListener('click', async () => {
    const id = document.getElementById('accId').value;
    if (!id) return;
    const ok = await showConfirm('این حساب حذف شود؟ تراکنش‌های مرتبط، بدون‌حساب می‌شوند.', { danger: true, okText: 'حذف شود' });
    if (!ok) return;
    accounts = accounts.filter(a => a.id !== id);
    transactions.forEach(t => { if (t.accountId === id) t.accountId = null; });
    persist();
    closeModal(modalAccount);
    renderAccounts();
    renderDashboard();
    toast('حساب حذف شد');
  });

  // ================= TRANSACTIONS =================
  const modalTx = document.getElementById('modalTx');
  const txForm = document.getElementById('txForm');
  const txAmountInput = document.getElementById('txAmount');
  attachAmountFormatting(txAmountInput);
  let currentTxType = 'income';

  const txDateY = document.getElementById('txDateY');
  const txDateM = document.getElementById('txDateM');
  const txDateD = document.getElementById('txDateD');
  attachDateGroupEvents(txDateY, txDateM, txDateD);

  function populateCategorySelectGeneric(selId, type, withCustom) {
    const sel = document.getElementById(selId);
    const list = type === 'income' ? categories.income : categories.expense;
    sel.innerHTML = list.map(c => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('') +
      (withCustom ? '<option value="__custom__">+ دستهٔ جدید…</option>' : '');
  }

  document.querySelectorAll('#modalTx .type-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      currentTxType = btn.dataset.type;
      document.querySelectorAll('#modalTx .type-btn').forEach(b => b.classList.toggle('active', b === btn));
      populateCategorySelectGeneric('txCategory', currentTxType, true);
      document.getElementById('customCategoryWrap').classList.add('hidden');
    });
  });

  document.getElementById('txCategory').addEventListener('change', (e) => {
    document.getElementById('customCategoryWrap').classList.toggle('hidden', e.target.value !== '__custom__');
  });

  function openTxModal(id) {
    const isEdit = !!id;
    document.getElementById('txModalTitle').textContent = isEdit ? 'ویرایش تراکنش' : 'تراکنش جدید';
    document.getElementById('btnDeleteTx').classList.toggle('hidden', !isEdit);
    refreshAccountSelects();

    if (isEdit) {
      const t = transactions.find(x => x.id === id);
      currentTxType = t.type;
      document.getElementById('txId').value = t.id;
      setAmountValue(txAmountInput, t.amount);
      document.getElementById('txAccount').value = t.accountId || '';
      document.getElementById('txNote').value = t.note || '';
      document.querySelectorAll('#modalTx .type-btn').forEach(b => b.classList.toggle('active', b.dataset.type === t.type));
      populateCategorySelectGeneric('txCategory', t.type, true);
      const sel = document.getElementById('txCategory');
      if ([...sel.options].some(o => o.value === t.category)) {
        sel.value = t.category;
        document.getElementById('customCategoryWrap').classList.add('hidden');
      } else {
        sel.value = '__custom__';
        document.getElementById('customCategoryWrap').classList.remove('hidden');
        document.getElementById('txCategoryCustom').value = t.category;
      }
      const { jy, jm, jd } = parseJalaliStr(t.date);
      setDateSelectValues(txDateY, txDateM, txDateD, jy, jm, jd);
    } else {
      txForm.reset();
      document.getElementById('txId').value = '';
      currentTxType = 'expense';
      document.querySelectorAll('#modalTx .type-btn').forEach(b => b.classList.toggle('active', b.dataset.type === 'expense'));
      populateCategorySelectGeneric('txCategory', 'expense', true);
      document.getElementById('customCategoryWrap').classList.add('hidden');
      setAmountValue(txAmountInput, '');
      const [jy, jm, jd] = getTodayJalali();
      setDateSelectValues(txDateY, txDateM, txDateD, jy, jm, jd);
      const accFilter = document.getElementById('filterAccount').value;
      if (accFilter !== 'all') document.getElementById('txAccount').value = accFilter;
    }
    showModal(modalTx);
  }
  document.getElementById('btnAddTx').addEventListener('click', () => openTxModal(null));

  txForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const id = document.getElementById('txId').value;
    let category = document.getElementById('txCategory').value;
    if (category === '__custom__') {
      category = document.getElementById('txCategoryCustom').value.trim();
      if (!category) return;
      const bucket = currentTxType === 'income' ? categories.income : categories.expense;
      if (!bucket.includes(category)) bucket.push(category);
    }
    const amount = getAmountValue(txAmountInput);
    if (!amount || amount <= 0) { toast('مبلغ را درست وارد کن'); return; }
    const data = {
      type: currentTxType,
      amount,
      accountId: document.getElementById('txAccount').value || null,
      category,
      date: formatJalaliStr(txDateY.value, txDateM.value, txDateD.value),
      note: document.getElementById('txNote').value.trim(),
    };

    if (data.type === 'expense' && data.accountId) {
      const avail = availableBalance(data.accountId, id || null);
      if (amount > avail) {
        const accLabel = accounts.find(a => a.id === data.accountId)?.label || '';
        const ok = await showConfirm(
          `این برداشت (${toman(amount)} ریال) از موجودی حساب «${accLabel}» (${toman(avail)} ریال) بیشتره.\nموجودی منفی می‌شود. ثبت شود؟`,
          { title: 'هشدار کسری موجودی', danger: true, okText: 'ثبت شود' }
        );
        if (!ok) return;
      }
    }

    if (id) {
      Object.assign(transactions.find(x => x.id === id), data);
      toast('تراکنش به‌روزرسانی شد');
    } else {
      transactions.push({ id: uid(), createdAt: Date.now(), ...data });
      toast('تراکنش ثبت شد');
    }
    persist();
    closeModal(modalTx);
    renderDashboard();
    renderAccounts();
    renderTransactionsView();
  });

  document.getElementById('btnDeleteTx').addEventListener('click', async () => {
    const id = document.getElementById('txId').value;
    if (!id) return;
    const ok = await showConfirm('این تراکنش حذف شود؟', { danger: true, okText: 'حذف شود' });
    if (!ok) return;
    transactions = transactions.filter(t => t.id !== id);
    persist();
    closeModal(modalTx);
    renderDashboard();
    renderAccounts();
    renderTransactionsView();
    toast('تراکنش حذف شد');
  });

  function renderTransactionsView() {
    refreshAccountSelects();
    refreshCategoryFilter();
    renderTxList();
  }

  function refreshCategoryFilter() {
    const sel = document.getElementById('filterCategory');
    const current = sel.value;
    const all = [...new Set([...categories.income, ...categories.expense, ...transactions.map(t => t.category)])];
    sel.innerHTML = '<option value="all">همهٔ دسته‌ها</option>' + all.map(c => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('');
    sel.value = all.includes(current) ? current : 'all';
  }

  const filterMonthSel = document.getElementById('filterMonthSel');
  const filterYearSel = document.getElementById('filterYearSel');
  buildMonthYearFilterSelects(filterMonthSel, filterYearSel, true);

  ['filterAccount', 'filterType', 'filterCategory', 'filterMonthSel', 'filterYearSel'].forEach(id => {
    document.getElementById(id).addEventListener('change', renderTxList);
  });

  function renderTxList() {
    const accF = document.getElementById('filterAccount').value;
    const typeF = document.getElementById('filterType').value;
    const catF = document.getElementById('filterCategory').value;
    const monthF = filterMonthSel.value;
    const yearF = filterYearSel.value;

    let list = [...transactions];
    if (accF !== 'all') list = list.filter(t => (t.accountId || '') === accF);
    if (typeF !== 'all') list = list.filter(t => t.type === typeF);
    if (catF !== 'all') list = list.filter(t => t.category === catF);
    if (monthF !== 'all') {
      const key = `${pad(yearF, 4)}-${pad(monthF, 2)}`;
      list = list.filter(t => monthKey(t.date) === key);
    }
    list.sort((a, b) => b.date.localeCompare(a.date) || b.createdAt - a.createdAt);

    const container = document.getElementById('txList');
    const empty = document.getElementById('txEmpty');
    container.innerHTML = '';
    empty.classList.toggle('hidden', list.length > 0);
    list.forEach(t => container.appendChild(txRowEl(t)));
  }

  // ================= REPORTS =================
  const reportMonthSel = document.getElementById('reportMonthSel');
  const reportYearSel = document.getElementById('reportYearSel');
  buildMonthYearFilterSelects(reportMonthSel, reportYearSel, false);
  reportMonthSel.addEventListener('change', renderReports);
  reportYearSel.addEventListener('change', renderReports);

  function renderReports() {
    const mk = `${pad(reportYearSel.value, 4)}-${pad(reportMonthSel.value, 2)}`;
    const list = transactions.filter(t => monthKey(t.date) === mk);
    let inc = 0, exp = 0;
    const byCat = {};
    for (const t of list) {
      if (t.type === 'income') inc += Number(t.amount);
      else { exp += Number(t.amount); byCat[t.category] = (byCat[t.category] || 0) + Number(t.amount); }
    }
    document.getElementById('reportIncomeTotal').textContent = toman(inc);
    document.getElementById('reportExpenseTotal').textContent = toman(exp);
    document.getElementById('reportNetTotal').textContent = toman(inc - exp);

    const bars = document.getElementById('reportCategoryBars');
    const empty = document.getElementById('reportEmpty');
    bars.innerHTML = '';
    const entries = Object.entries(byCat).sort((a, b) => b[1] - a[1]);
    empty.classList.toggle('hidden', entries.length > 0 || inc > 0);
    const max = entries.length ? entries[0][1] : 1;
    entries.forEach(([cat, amt]) => {
      const row = document.createElement('div');
      row.className = 'cat-bar-row';
      row.innerHTML = `
        <div class="cat-bar-top"><span>${escapeHtml(cat)}</span><strong>${toman(amt)}</strong></div>
        <div class="cat-bar-track"><div class="cat-bar-fill" style="width:${Math.max(4, (amt / max) * 100)}%"></div></div>
      `;
      bars.appendChild(row);
    });
  }

  // ================= SMS IMPORT =================
  const smsAmountInput = document.getElementById('smsAmount');
  attachAmountFormatting(smsAmountInput);
  const smsDateY = document.getElementById('smsDateY');
  const smsDateM = document.getElementById('smsDateM');
  const smsDateD = document.getElementById('smsDateD');
  attachDateGroupEvents(smsDateY, smsDateM, smsDateD);
  let currentSmsType = 'expense';

  document.querySelectorAll('#view-sms .type-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      currentSmsType = btn.dataset.smstype;
      document.querySelectorAll('#view-sms .type-btn').forEach(b => b.classList.toggle('active', b === btn));
      populateCategorySelectGeneric('smsCategory', currentSmsType, false);
    });
  });

  function normalizePersianText(text) {
    return toEnglishDigits(text)
      .replace(/[\u200c\u00a0]/g, ' ')
      .replace(/ي/g, 'ی')   // Arabic Yeh -> Persian Yeh
      .replace(/ك/g, 'ک')   // Arabic Kaf -> Persian Kaf
      .replace(/‌/g, ' ');
  }

  function parseBankSms(text) {
    const norm = normalizePersianText(text);
    const result = { type: null, amount: 0, unitNote: '', accountId: null, category: null, jy: null, jm: null, jd: null };

    // Lines mentioning balance (مانده) are excluded from amount/type searches so the
    // running balance is never mistaken for the transaction amount.
    const searchText = norm.split('\n').filter(l => !/مانده/.test(l)).join('\n');

    // --- type + amount: bank SMS almost always attach a +/- sign to the actual
    // transaction amount (either right before or right after the number), while the
    // balance figure never carries a sign. This is far more reliable than keywords.
    // Only comma-grouped numbers count here (real amounts are formatted "1,234,567");
    // this deliberately excludes dash-separated account/card numbers like "800-4442879",
    // which have no commas and would otherwise be mistaken for a signed amount.
    let sign = null, rawAmount = '';
    let m = searchText.match(/([+-])\s*(\d{1,3}(?:,\d{3})+)/);
    if (m) { sign = m[1]; rawAmount = m[2]; }
    if (!sign) {
      m = searchText.match(/(\d{1,3}(?:,\d{3})+)\s*([+-])/);
      if (m) { rawAmount = m[1]; sign = m[2]; }
    }
    if (sign) result.type = sign === '+' ? 'income' : 'expense';

    if (!rawAmount) {
      // fallback for banks that don't use a sign at all
      let amountMatch = searchText.match(/مبلغ[:\s]*([\d,]{4,})/);
      if (!amountMatch) amountMatch = searchText.match(/([\d,]{4,})\s*(ریال|تومان)/);
      if (!amountMatch) amountMatch = searchText.match(/\b\d{1,3}(,\d{3})+\b/);
      rawAmount = amountMatch ? (amountMatch[1] || amountMatch[0]) : '';
    }
    let amount = parseInt(String(rawAmount).replace(/,/g, ''), 10) || 0;

    // The app stores everything in Rial. Bank SMS report amounts in Rial by default
    // (even with no unit word); only convert when تومان is stated explicitly.
    if (amount && /تومان/.test(searchText)) {
      amount = amount * 10;
      result.unitNote = '(از تومان به ریال تبدیل شد — بررسی کن)';
    }
    result.amount = amount;

    // --- type fallback via keywords, if no sign was found
    if (!result.type) {
      const incomeKw = ['واریز', 'سود', 'دریافت وجه', 'بستانکار', 'افزایش موجودی'];
      const expenseKw = ['برداشت', 'خرید', 'پایانه فروش', 'انتقال وجه', 'پرداخت', 'بدهکار', 'کسر از حساب'];
      if (expenseKw.some(k => norm.includes(k))) result.type = 'expense';
      else if (incomeKw.some(k => norm.includes(k))) result.type = 'income';
    }

    // --- account: either "حساب:"/"کارت:" followed by digits, or a leading
    // برداشت:/واریز:/... label followed directly by an account number
    let accDigits = '';
    let accMatch = norm.match(/(?:حساب|کارت)[:\s]*([\d\-]{3,25})/);
    if (!accMatch) accMatch = norm.match(/(?:برداشت|واریز|خرید|پرداخت|انتقال)[:\s]*([\d\-]{5,25})/);
    if (accMatch) accDigits = accMatch[1].replace(/\D/g, '');
    if (accDigits) {
      const tail = accDigits.slice(-4);
      const found = accounts.find(a => (a.accountNumber || '').replace(/\D/g, '').slice(-4) === tail);
      if (found) result.accountId = found.id;
    }

    // --- date: try full YYYY/MM/DD first, then M/D-H:MM, then MMDD - H:MM
    const [todayJy] = getTodayJalali();
    let dateMatch = norm.match(/(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})/);
    if (dateMatch) {
      result.jy = parseInt(dateMatch[1], 10);
      result.jm = parseInt(dateMatch[2], 10);
      result.jd = parseInt(dateMatch[3], 10);
    } else if ((dateMatch = norm.match(/(\d{1,2})\/(\d{1,2})-(\d{1,2}):(\d{2})/))) {
      result.jy = todayJy;
      result.jm = parseInt(dateMatch[1], 10);
      result.jd = parseInt(dateMatch[2], 10);
    } else if ((dateMatch = norm.match(/(\d{2})(\d{2})\s*-\s*(\d{1,2}):(\d{2})/))) {
      result.jy = todayJy;
      result.jm = parseInt(dateMatch[1], 10);
      result.jd = parseInt(dateMatch[2], 10);
    } else {
      const [jy, jm, jd] = getTodayJalali();
      result.jy = jy; result.jm = jm; result.jd = jd;
    }

    // --- category guess
    if (result.type === 'expense') {
      if (/پایانه فروش|خرید/.test(norm)) result.category = 'خرید';
      else if (/قبض/.test(norm)) result.category = 'قبض';
    } else if (result.type === 'income' && /سود/.test(norm)) {
      result.category = 'سود';
    }
    return result;
  }

  document.getElementById('btnParseSms').addEventListener('click', () => {
    const text = document.getElementById('smsInput').value.trim();
    if (!text) { toast('متن پیامک را وارد کن'); return; }
    const parsed = parseBankSms(text);
    showSmsPreview(parsed);
  });

  function showSmsPreview(parsed) {
    refreshAccountSelects();
    currentSmsType = parsed.type || 'expense';
    document.querySelectorAll('#view-sms .type-btn').forEach(b => b.classList.toggle('active', b.dataset.smstype === currentSmsType));
    populateCategorySelectGeneric('smsCategory', currentSmsType, false);
    setAmountValue(smsAmountInput, parsed.amount);
    document.getElementById('smsAccount').value = parsed.accountId || '';
    if (parsed.category) {
      const sel = document.getElementById('smsCategory');
      if ([...sel.options].some(o => o.value === parsed.category)) sel.value = parsed.category;
    }
    setDateSelectValues(smsDateY, smsDateM, smsDateD, parsed.jy, parsed.jm, parsed.jd);
    document.getElementById('smsNote').value = parsed.unitNote || '';
    document.getElementById('smsParseNote').textContent = parsed.type
      ? 'نتیجهٔ تشخیص خودکار — در صورت نیاز اصلاح کن'
      : 'نوع تراکنش تشخیص داده نشد — لطفاً بررسی و انتخاب کن';
    document.getElementById('smsPreview').classList.remove('hidden');
  }

  document.getElementById('btnConfirmSms').addEventListener('click', async () => {
    const amount = getAmountValue(smsAmountInput);
    if (!amount || amount <= 0) { toast('مبلغ را درست وارد کن'); return; }
    const date = formatJalaliStr(smsDateY.value, smsDateM.value, smsDateD.value);
    const tx = {
      id: uid(), createdAt: Date.now(),
      type: currentSmsType,
      amount,
      accountId: document.getElementById('smsAccount').value || null,
      category: document.getElementById('smsCategory').value,
      date,
      note: document.getElementById('smsNote').value.trim(),
    };

    if (tx.type === 'expense' && tx.accountId) {
      const avail = availableBalance(tx.accountId, null);
      if (amount > avail) {
        const accLabel = accounts.find(a => a.id === tx.accountId)?.label || '';
        const ok = await showConfirm(
          `این برداشت (${toman(amount)} ریال) از موجودی حساب «${accLabel}» (${toman(avail)} ریال) بیشتره.\nموجودی منفی می‌شود. ثبت شود؟`,
          { title: 'هشدار کسری موجودی', danger: true, okText: 'ثبت شود' }
        );
        if (!ok) return;
      }
    }

    transactions.push(tx);
    persist();
    document.getElementById('smsPreview').classList.add('hidden');
    document.getElementById('smsInput').value = '';
    renderDashboard();
    renderAccounts();
    renderTransactionsView();
    toast('تراکنش از پیامک ثبت شد');
  });

  document.getElementById('btnDiscardSms').addEventListener('click', () => {
    document.getElementById('smsPreview').classList.add('hidden');
  });

  // ================= MODAL HELPERS =================
  function showModal(el) { el.classList.remove('hidden'); document.body.style.overflow = 'hidden'; }
  function closeModal(el) { el.classList.add('hidden'); document.body.style.overflow = ''; }
  document.querySelectorAll('.modal-overlay').forEach(overlay => {
    overlay.addEventListener('click', (e) => { if (e.target === overlay) closeModal(overlay); });
    overlay.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => closeModal(overlay)));
  });

  // In-app replacement for the native browser confirm() dialog.
  const modalConfirm = document.getElementById('modalConfirm');
  const confirmTitleEl = document.getElementById('confirmTitle');
  const confirmMessageEl = document.getElementById('confirmMessage');
  const confirmOkBtn = document.getElementById('confirmOkBtn');
  const confirmCancelBtn = document.getElementById('confirmCancelBtn');

  function showConfirm(message, opts = {}) {
    return new Promise((resolve) => {
      confirmTitleEl.textContent = opts.title || '';
      confirmTitleEl.classList.toggle('hidden', !opts.title);
      confirmMessageEl.textContent = message;
      confirmOkBtn.textContent = opts.okText || 'تأیید';
      confirmCancelBtn.textContent = opts.cancelText || 'انصراف';
      confirmOkBtn.className = opts.danger ? 'btn-danger' : 'btn-primary';

      const cleanup = (result) => {
        closeModal(modalConfirm);
        confirmOkBtn.removeEventListener('click', onOk);
        confirmCancelBtn.removeEventListener('click', onCancel);
        modalConfirm.removeEventListener('click', onOverlay);
        resolve(result);
      };
      const onOk = () => cleanup(true);
      const onCancel = () => cleanup(false);
      const onOverlay = (e) => { if (e.target === modalConfirm) cleanup(false); };

      confirmOkBtn.addEventListener('click', onOk);
      confirmCancelBtn.addEventListener('click', onCancel);
      modalConfirm.addEventListener('click', onOverlay);
      showModal(modalConfirm);
    });
  }

  // ================= MENU: backup / restore / wipe =================
  const modalMenu = document.getElementById('modalMenu');
  document.getElementById('btnMenu').addEventListener('click', () => showModal(modalMenu));

  document.getElementById('btnExport').addEventListener('click', () => {
    const payload = { accounts, transactions, categories, exportedAt: new Date().toISOString(), version: 1 };
    const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `daftardari-backup-${new Date().toISOString().slice(0, 10)}.json`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
    toast('فایل پشتیبان دانلود شد');
  });

  document.getElementById('importFile').addEventListener('change', (e) => {
    const file = e.target.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = async () => {
      try {
        const data = JSON.parse(reader.result);
        if (!Array.isArray(data.accounts) || !Array.isArray(data.transactions)) throw new Error('bad file');
        const ok = await showConfirm('بازیابی، اطلاعات فعلی را جایگزین می‌کند. ادامه می‌دهی؟', { danger: true, okText: 'بازیابی شود' });
        if (!ok) { e.target.value = ''; return; }
        accounts = data.accounts;
        transactions = data.transactions;
        categories = data.categories && data.categories.income ? data.categories : categories;
        persist();
        closeModal(modalMenu);
        navTo('dashboard');
        toast('بازیابی با موفقیت انجام شد');
      } catch (err) {
        toast('فایل پشتیبان معتبر نیست');
      }
      e.target.value = '';
    };
    reader.readAsText(file);
  });

  document.getElementById('btnWipe').addEventListener('click', async () => {
    const ok1 = await showConfirm('همهٔ حساب‌ها و تراکنش‌ها برای همیشه حذف شوند؟ این کار قابل بازگشت نیست.', { danger: true, okText: 'ادامه' });
    if (!ok1) return;
    const ok2 = await showConfirm('مطمئنی؟ پیشنهاد می‌شود قبل از این کار یک فایل پشتیبان بگیری.', { danger: true, okText: 'بله، پاک کن' });
    if (!ok2) return;
    accounts = [];
    transactions = [];
    categories = { income: [...DEFAULT_INCOME_CATS], expense: [...DEFAULT_EXPENSE_CATS] };
    persist();
    closeModal(modalMenu);
    navTo('dashboard');
    toast('همهٔ اطلاعات پاک شد');
  });

  // ================= INIT =================
  initLock();
  renderDashboard();
  renderAccounts();

  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('service-worker.js').catch(() => {});
    });
  }
})();
