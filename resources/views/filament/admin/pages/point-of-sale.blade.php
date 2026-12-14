@php
    $tenant = \Filament\Facades\Filament::getTenant();
    $posConfig = [
        'companyName' => $tenant->name,
        'operatorName' => auth()->user()->name,
        'csrf' => csrf_token(),
        'exitUrl' => \App\Filament\Admin\Pages\Dashboard::getUrl(tenant: $tenant),
        'registersUrl' => \App\Filament\Admin\Resources\CashRegisterSessionResource::getUrl('index', tenant: $tenant),
        'urls' => [
            'state' => route('admin.pos.state', $tenant->uuid),
            'products' => route('admin.pos.products', $tenant->uuid),
            'clients' => route('admin.pos.clients', $tenant->uuid),
            'open' => route('admin.pos.register.open', $tenant->uuid),
            'close' => route('admin.pos.register.close', $tenant->uuid),
            'sell' => route('admin.pos.sell', $tenant->uuid),
        ],
    ];
@endphp

<x-filament-panels::page>
    {{-- Como no Painel de Pedidos, as classes do Tailwind cru não existem no
         CSS compilado do Filament: tudo aqui é CSS escopado em .pos-*. --}}
    <style>
        .pos { position: fixed; inset: 0; z-index: 1000; display: flex; flex-direction: column; background: #0c0c0f; color: #f4f4f5; font-family: inherit; }
        .pos * { box-sizing: border-box; }
        .pos button { font-family: inherit; }
        .pos-top { display: flex; align-items: center; gap: 16px; padding: 14px 24px; border-bottom: 1px solid #1f1f25; background: #111116; }
        .pos-brand { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .pos-logo { width: 38px; height: 38px; border-radius: 10px; background: linear-gradient(135deg, #10b981, #0ea5e9); display: grid; place-items: center; font-weight: 800; color: #04120d; font-size: 18px; flex: none; }
        .pos-brand h1 { margin: 0; font-size: 16px; font-weight: 700; color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pos-brand p { margin: 0; font-size: 12px; color: #8b8b96; }
        .pos-spacer { flex: 1; }
        .pos-pill { display: inline-flex; align-items: center; gap: 8px; padding: 7px 12px; border-radius: 999px; font-size: 12px; border: 1px solid; white-space: nowrap; }
        .pos-pill.ok { color: #6ee7b7; background: rgba(16,185,129,.1); border-color: rgba(16,185,129,.3); }
        .pos-pill.off { color: #fcd34d; background: rgba(245,158,11,.1); border-color: rgba(245,158,11,.3); }
        .pos-dot { width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
        .pos-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; border-radius: 10px; padding: 9px 14px; font-size: 13px; font-weight: 600; cursor: pointer; border: 1px solid #2a2a32; background: #18181d; color: #e4e4e7; transition: background .15s, border-color .15s, transform .05s; }
        .pos-btn:hover { background: #202027; border-color: #3a3a44; }
        .pos-btn:active { transform: translateY(1px); }
        .pos-btn:disabled { opacity: .45; cursor: not-allowed; }
        .pos-btn.primary { background: #10b981; border-color: #10b981; color: #03130d; }
        .pos-btn.primary:hover { background: #34d399; }
        .pos-btn.danger { color: #fda4af; }
        .pos-kbd { font-size: 10px; font-weight: 700; padding: 2px 6px; border-radius: 5px; background: rgba(255,255,255,.08); color: #a1a1aa; letter-spacing: .02em; }
        .pos-btn.primary .pos-kbd { background: rgba(0,0,0,.15); color: #064e3b; }

        .pos-main { flex: 1; display: grid; grid-template-columns: minmax(0, 1fr) 400px; min-height: 0; }
        .pos-left { display: flex; flex-direction: column; min-height: 0; padding: 20px 24px; gap: 16px; }
        .pos-scan { position: relative; }
        .pos-scan-box { display: flex; align-items: center; gap: 12px; background: #15151a; border: 2px solid #26262e; border-radius: 14px; padding: 0 16px; transition: border-color .15s, box-shadow .15s; }
        .pos-scan-box:focus-within { border-color: #10b981; box-shadow: 0 0 0 4px rgba(16,185,129,.12); }
        .pos-scan-box svg { flex: none; color: #6b6b76; }
        .pos-scan input { flex: 1; background: transparent; border: 0; outline: 0; color: #fff; font-size: 22px; padding: 16px 0; min-width: 0; }
        .pos-scan input::placeholder { color: #55555f; }
        .pos-qty-chip { font-size: 14px; font-weight: 700; color: #03130d; background: #10b981; border-radius: 8px; padding: 4px 10px; }
        .pos-suggest { position: absolute; top: calc(100% + 6px); left: 0; right: 0; background: #17171c; border: 1px solid #2a2a32; border-radius: 12px; overflow: hidden; z-index: 5; box-shadow: 0 16px 40px rgba(0,0,0,.5); }
        .pos-suggest button { width: 100%; display: flex; align-items: center; gap: 12px; padding: 12px 16px; background: transparent; border: 0; border-bottom: 1px solid #222229; color: #e4e4e7; text-align: left; cursor: pointer; font-size: 14px; }
        .pos-suggest button.active, .pos-suggest button:hover { background: #1f2a26; }
        .pos-suggest .name { flex: 1; }
        .pos-suggest .meta { font-size: 12px; color: #8b8b96; }
        .pos-suggest .price { font-weight: 700; color: #6ee7b7; }

        .pos-cart { flex: 1; min-height: 0; overflow-y: auto; background: #111116; border: 1px solid #1f1f25; border-radius: 14px; }
        .pos-cart-head, .pos-line { display: grid; grid-template-columns: 44px minmax(0, 1fr) 150px 110px 120px 44px; align-items: center; gap: 8px; padding: 0 16px; }
        .pos-cart-head { position: sticky; top: 0; background: #111116; font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #6b6b76; height: 40px; border-bottom: 1px solid #1f1f25; z-index: 1; }
        .pos-line { min-height: 58px; border-bottom: 1px solid #1a1a20; font-size: 15px; }
        .pos-line.flash { animation: pos-flash .7s ease-out; }
        @keyframes pos-flash { from { background: rgba(16,185,129,.18); } to { background: transparent; } }
        .pos-line .idx { color: #55555f; font-size: 13px; }
        .pos-line .pname { font-weight: 600; color: #fff; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pos-line .pcode { font-size: 11px; color: #6b6b76; }
        .pos-line .warn { font-size: 11px; color: #fbbf24; }
        .r { text-align: right; }
        .pos-stepper { display: inline-flex; align-items: center; border: 1px solid #2a2a32; border-radius: 10px; overflow: hidden; }
        .pos-stepper button { width: 34px; height: 34px; border: 0; background: #18181d; color: #e4e4e7; font-size: 18px; cursor: pointer; }
        .pos-stepper button:hover { background: #24242b; }
        .pos-stepper input { width: 52px; height: 34px; text-align: center; border: 0; background: #0f0f13; color: #fff; font-size: 15px; font-weight: 700; outline: 0; }
        .pos-remove { width: 34px; height: 34px; border-radius: 9px; border: 0; background: transparent; color: #71717a; cursor: pointer; display: grid; place-items: center; }
        .pos-remove:hover { background: rgba(244,63,94,.12); color: #fb7185; }
        .pos-empty { height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 10px; color: #55555f; text-align: center; padding: 40px; }
        .pos-empty .icon { width: 72px; height: 72px; border-radius: 20px; background: #16161b; display: grid; place-items: center; color: #3f3f46; }
        .pos-empty strong { color: #a1a1aa; font-size: 16px; }
        .pos-hints { display: flex; flex-wrap: wrap; gap: 14px; font-size: 12px; color: #6b6b76; }
        .pos-hints span { display: inline-flex; align-items: center; gap: 6px; }

        .pos-right { border-left: 1px solid #1f1f25; background: #111116; display: flex; flex-direction: column; min-height: 0; }
        .pos-total { padding: 22px 24px 18px; border-bottom: 1px solid #1f1f25; }
        .pos-total .label { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; color: #8b8b96; }
        .pos-total .value { font-size: 46px; font-weight: 800; color: #fff; letter-spacing: -.02em; line-height: 1.1; margin-top: 4px; font-variant-numeric: tabular-nums; }
        .pos-total .sub { display: flex; justify-content: space-between; font-size: 13px; color: #a1a1aa; margin-top: 10px; }
        .pos-total .sub b { color: #e4e4e7; font-weight: 600; }
        .pos-panel { flex: 1; overflow-y: auto; padding: 18px 24px; display: flex; flex-direction: column; gap: 16px; }
        .pos-section-title { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; color: #8b8b96; margin: 0 0 8px; }
        .pos-pay { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .pos-pay button { display: flex; flex-direction: column; align-items: flex-start; gap: 4px; padding: 12px 14px; border-radius: 12px; border: 1.5px solid #26262e; background: #15151a; color: #e4e4e7; cursor: pointer; text-align: left; transition: border-color .15s, background .15s; }
        .pos-pay button:hover { border-color: #3a3a44; }
        .pos-pay button.on { border-color: #10b981; background: rgba(16,185,129,.1); }
        .pos-pay button .t { font-size: 14px; font-weight: 700; display: flex; justify-content: space-between; width: 100%; align-items: center; }
        .pos-pay button .d { font-size: 11px; color: #8b8b96; }
        .pos-field label { display: block; font-size: 12px; color: #a1a1aa; margin-bottom: 6px; }
        .pos-input { width: 100%; background: #0f0f13; border: 1.5px solid #26262e; border-radius: 10px; color: #fff; font-size: 18px; padding: 10px 12px; outline: 0; font-variant-numeric: tabular-nums; }
        .pos-input:focus { border-color: #10b981; }
        .pos-change { display: flex; justify-content: space-between; align-items: baseline; padding: 12px 14px; border-radius: 12px; background: rgba(16,185,129,.08); border: 1px solid rgba(16,185,129,.25); }
        .pos-change span { color: #a7f3d0; font-size: 13px; }
        .pos-change b { color: #6ee7b7; font-size: 26px; font-variant-numeric: tabular-nums; }
        .pos-change.short { background: rgba(244,63,94,.08); border-color: rgba(244,63,94,.3); }
        .pos-change.short span, .pos-change.short b { color: #fda4af; }
        .pos-quick { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 8px; }
        .pos-quick button { flex: 1; min-width: 60px; padding: 7px 0; border-radius: 8px; border: 1px solid #26262e; background: #15151a; color: #d4d4d8; font-size: 13px; cursor: pointer; }
        .pos-quick button:hover { border-color: #10b981; }
        .pos-client-list { margin-top: 6px; border: 1px solid #26262e; border-radius: 10px; overflow: hidden; }
        .pos-client-list button { width: 100%; text-align: left; padding: 9px 12px; background: #15151a; border: 0; border-bottom: 1px solid #222229; color: #e4e4e7; cursor: pointer; font-size: 13px; }
        .pos-client-list button:hover { background: #1f2a26; }
        .pos-client-chosen { display: flex; justify-content: space-between; align-items: center; padding: 10px 12px; border-radius: 10px; background: rgba(99,102,241,.12); border: 1px solid rgba(99,102,241,.35); color: #c7d2fe; font-size: 14px; }
        .pos-actions { padding: 16px 24px 20px; border-top: 1px solid #1f1f25; display: flex; flex-direction: column; gap: 8px; }
        .pos-finish { width: 100%; padding: 18px; font-size: 18px; border-radius: 14px; }
        .pos-error { padding: 10px 12px; border-radius: 10px; background: rgba(244,63,94,.1); border: 1px solid rgba(244,63,94,.3); color: #fecdd3; font-size: 13px; }

        .pos-modal-bg { position: fixed; inset: 0; z-index: 1100; background: rgba(5,5,8,.78); backdrop-filter: blur(4px); display: grid; place-items: center; padding: 20px; }
        .pos-modal { width: 100%; max-width: 460px; background: #15151a; border: 1px solid #2a2a32; border-radius: 18px; padding: 24px; box-shadow: 0 30px 80px rgba(0,0,0,.6); }
        .pos-modal h2 { margin: 0 0 4px; font-size: 20px; color: #fff; }
        .pos-modal p.lead { margin: 0 0 18px; font-size: 13px; color: #a1a1aa; }
        .pos-modal .rows { display: flex; flex-direction: column; gap: 6px; margin-bottom: 16px; }
        .pos-modal .rows div { display: flex; justify-content: space-between; font-size: 14px; color: #d4d4d8; padding: 6px 0; border-bottom: 1px dashed #26262e; }
        .pos-modal .rows div b { color: #fff; font-variant-numeric: tabular-nums; }
        .pos-modal .foot { display: flex; gap: 8px; margin-top: 18px; }
        .pos-modal .foot .pos-btn { flex: 1; padding: 13px; }
        .pos-diff { margin-top: 10px; padding: 10px 12px; border-radius: 10px; font-size: 14px; display: flex; justify-content: space-between; }
        .pos-diff.ok { background: rgba(16,185,129,.1); color: #6ee7b7; }
        .pos-diff.bad { background: rgba(244,63,94,.1); color: #fda4af; }
        .pos-success { text-align: center; }
        .pos-success .check { width: 64px; height: 64px; border-radius: 50%; background: rgba(16,185,129,.15); color: #34d399; display: grid; place-items: center; margin: 0 auto 14px; }
        .pos-success .change { font-size: 40px; font-weight: 800; color: #6ee7b7; margin: 4px 0 2px; font-variant-numeric: tabular-nums; }

        .pos-toast { position: fixed; bottom: 24px; left: 50%; transform: translateX(-50%); z-index: 1200; padding: 12px 18px; border-radius: 12px; font-size: 14px; background: #1c1c22; border: 1px solid #3a3a44; color: #f4f4f5; box-shadow: 0 12px 32px rgba(0,0,0,.5); }
        .pos-toast.error { border-color: rgba(244,63,94,.5); color: #fecdd3; }

        @media (max-width: 1100px) {
            .pos-main { grid-template-columns: minmax(0, 1fr) 340px; }
            .pos-cart-head, .pos-line { grid-template-columns: 30px minmax(0, 1fr) 130px 90px 100px 36px; padding: 0 10px; }
            .pos-total .value { font-size: 36px; }
        }
        [x-cloak] { display: none !important; }
        /* A ajuda guiada do painel não se aplica ao PDV e cobriria o botão de finalizar. */
        #comere-help-fab, #comere-help-panel { display: none !important; }
    </style>

    <script>
        window.posApp = function (config) {
            const brl = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
            let audio = null;

            return {
                config,
                loading: true,
                register: null,
                settings: {},
                paymentMethods: [],
                cart: [],
                query: '',
                pendingQty: 1,
                suggestions: [],
                activeSuggestion: 0,
                payment: 'cash',
                received: '',
                discount: '',
                client: null,
                clientName: '',
                clientQuery: '',
                clientResults: [],
                busy: false,
                error: null,
                toast: null,
                modal: null,
                openingAmount: '',
                countedCash: '',
                closingNotes: '',
                lastSale: null,
                lastClosed: null,
                flashUuid: null,

                async init() {
                    await this.loadState();
                    this.loading = false;
                    this.$nextTick(() => this.focusScan());
                    window.addEventListener('keydown', (e) => this.onKey(e));
                },

                money(v) { return brl.format(Number(v || 0)); },
                parse(v) {
                    if (v === null || v === undefined || v === '') return 0;
                    let s = String(v).replace(/[^\d,.-]/g, '');
                    if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
                    const n = parseFloat(s);
                    return isNaN(n) ? 0 : n;
                },

                get itemsCount() { return this.cart.reduce((s, l) => s + l.quantity, 0); },
                unitPrice(line) { return this.payment === 'favored' && line.favored_price ? line.favored_price : line.price; },
                get subtotal() { return Math.round(this.cart.reduce((s, l) => s + this.unitPrice(l) * l.quantity, 0) * 100) / 100; },
                get discountValue() { return Math.min(this.parse(this.discount), this.subtotal); },
                get maxDiscount() { return this.settings.allow_discount ? Math.round(this.subtotal * (this.settings.max_discount_percent || 0)) / 100 : 0; },
                get total() { return Math.max(0, Math.round((this.subtotal - this.discountValue) * 100) / 100); },
                get receivedValue() { return this.received === '' ? this.total : this.parse(this.received); },
                get change() { return Math.round((this.receivedValue - this.total) * 100) / 100; },
                get needsRegister() { return this.settings.require_open_register && !this.register; },
                get canFinish() {
                    if (this.busy || this.cart.length === 0 || this.needsRegister) return false;
                    if (this.payment === 'cash' && this.change < 0) return false;
                    if (this.payment === 'favored' && !this.client && !this.clientName.trim()) return false;
                    if (this.discountValue > this.maxDiscount + 0.001) return false;
                    return true;
                },
                get quickCash() {
                    const t = this.total;
                    const notes = [2, 5, 10, 20, 50, 100, 200];
                    const options = new Set();
                    for (const n of notes) {
                        const v = Math.ceil(t / n) * n;
                        if (v > t) options.add(v);
                        if (options.size >= 4) break;
                    }
                    return [...options];
                },

                async request(url, options = {}) {
                    const res = await fetch(url, {
                        credentials: 'same-origin',
                        ...options,
                        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.config.csrf, ...(options.headers || {}) },
                    });
                    const body = await res.json().catch(() => ({}));
                    if (!res.ok) {
                        const first = body.errors ? Object.values(body.errors)[0] : null;
                        throw new Error((Array.isArray(first) ? first[0] : first) || body.message || 'Algo deu errado. Tente de novo.');
                    }
                    return body;
                },

                async loadState() {
                    try {
                        const { data } = await this.request(this.config.urls.state);
                        this.register = data.register;
                        this.settings = data.settings;
                        this.paymentMethods = data.payment_methods;
                        if (this.needsRegister) this.openModal('open');
                    } catch (e) { this.showToast(e.message, true); }
                },

                focusScan() { if (!this.modal && this.$refs.scan) this.$refs.scan.focus(); },

                beep(ok = true) {
                    if (!this.settings.beep_on_scan) return;
                    try {
                        audio = audio || new (window.AudioContext || window.webkitAudioContext)();
                        const o = audio.createOscillator(); const g = audio.createGain();
                        o.type = 'square'; o.frequency.value = ok ? 1250 : 220;
                        g.gain.value = 0.05; o.connect(g); g.connect(audio.destination);
                        o.start(); o.stop(audio.currentTime + (ok ? 0.08 : 0.25));
                    } catch (e) {}
                },

                onScanInput() {
                    // "3*" define a quantidade do próximo produto bipado.
                    const m = this.query.match(/^(\d{1,4})\*$/);
                    if (m) { this.pendingQty = Math.max(1, parseInt(m[1], 10)); this.query = ''; this.suggestions = []; return; }
                    clearTimeout(this._t);
                    const q = this.query.trim();
                    if (q.length < 2 || /^\d{6,}$/.test(q)) { this.suggestions = []; return; }
                    this._t = setTimeout(() => this.search(q, false), 220);
                },

                async search(q, fromEnter) {
                    try {
                        const res = await this.request(this.config.urls.products + '?q=' + encodeURIComponent(q));
                        if (q !== this.query.trim()) return;
                        if (fromEnter && (res.exact || res.data.length === 1)) { this.add(res.data[0]); return; }
                        if (fromEnter && res.data.length === 0) { this.beep(false); this.showToast('Produto não encontrado: ' + q, true); this.query = ''; return; }
                        this.suggestions = res.data; this.activeSuggestion = 0;
                    } catch (e) { this.showToast(e.message, true); }
                },

                onScanKey(e) {
                    if (e.key === 'ArrowDown' && this.suggestions.length) { e.preventDefault(); this.activeSuggestion = (this.activeSuggestion + 1) % this.suggestions.length; }
                    else if (e.key === 'ArrowUp' && this.suggestions.length) { e.preventDefault(); this.activeSuggestion = (this.activeSuggestion - 1 + this.suggestions.length) % this.suggestions.length; }
                    else if (e.key === 'Enter') {
                        e.preventDefault();
                        if (this.suggestions.length) { this.add(this.suggestions[this.activeSuggestion]); return; }
                        const q = this.query.trim();
                        if (q) this.search(q, true);
                    }
                },

                add(product) {
                    if (!product) return;
                    const qty = this.pendingQty;
                    const line = this.cart.find(l => l.uuid === product.uuid);
                    if (line) { line.quantity += qty; this.cart.splice(this.cart.indexOf(line), 1); this.cart.push(line); }
                    else this.cart.push({ ...product, quantity: qty });
                    this.flashUuid = product.uuid;
                    setTimeout(() => { if (this.flashUuid === product.uuid) this.flashUuid = null; }, 700);
                    this.pendingQty = 1; this.query = ''; this.suggestions = []; this.error = null;
                    this.beep(true);
                    this.$nextTick(() => { const el = this.$refs.cart; if (el) el.scrollTop = el.scrollHeight; this.focusScan(); });
                },

                setQty(line, value) {
                    const q = parseInt(value, 10);
                    if (isNaN(q) || q < 1) { line.quantity = 1; return; }
                    line.quantity = Math.min(q, 9999);
                },
                remove(line) { this.cart.splice(this.cart.indexOf(line), 1); this.focusScan(); },
                removeLast() { if (this.cart.length) this.cart.pop(); },
                clearSale() {
                    this.cart = []; this.discount = ''; this.received = ''; this.client = null; this.clientName = '';
                    this.clientQuery = ''; this.clientResults = []; this.error = null; this.payment = 'cash'; this.pendingQty = 1;
                    this.focusScan();
                },

                choosePayment(key) {
                    if (!this.paymentMethods.find(p => p.key === key)) return;
                    this.payment = key; this.error = null;
                    if (key === 'cash') this.$nextTick(() => this.$refs.received && this.$refs.received.focus());
                    if (key === 'favored') this.$nextTick(() => this.$refs.clientSearch && this.$refs.clientSearch.focus());
                },

                async searchClients() {
                    clearTimeout(this._ct);
                    const q = this.clientQuery.trim();
                    this.clientName = q;
                    if (q.length < 2) { this.clientResults = []; return; }
                    this._ct = setTimeout(async () => {
                        try { this.clientResults = (await this.request(this.config.urls.clients + '?q=' + encodeURIComponent(q))).data; } catch (e) {}
                    }, 250);
                },
                pickClient(c) { this.client = c; this.clientResults = []; this.clientQuery = ''; },

                async finish() {
                    if (!this.canFinish) return;
                    this.busy = true; this.error = null;
                    try {
                        const payload = {
                            items: this.cart.map(l => ({ product: l.uuid, quantity: l.quantity })),
                            payment_method: this.payment,
                            discount_amount: this.discountValue || null,
                            received_amount: this.payment === 'cash' ? this.receivedValue : null,
                            client: this.payment === 'favored' && this.client ? this.client.uuid : null,
                            client_name: this.payment === 'favored' && !this.client ? this.clientName.trim() : null,
                        };
                        const { data } = await this.request(this.config.urls.sell, { method: 'POST', body: JSON.stringify(payload) });
                        this.register = data.register;
                        this.lastSale = data.order;
                        this.clearSale();
                        this.openModal('success');
                        if (this.settings.auto_print_receipt) this.printReceipt();
                    } catch (e) { this.error = e.message; this.beep(false); }
                    finally { this.busy = false; }
                },

                printReceipt() {
                    if (!this.lastSale) return;
                    window.open(this.lastSale.receipt_url + '?print=1', 'cupom', 'width=420,height=720');
                },

                openModal(name) {
                    this.modal = name;
                    this.$nextTick(() => {
                        const el = this.$refs[name + 'Input'];
                        if (el) el.focus();
                    });
                },
                closeModal() { if (this.modal === 'open' && this.needsRegister) return; this.modal = null; this.$nextTick(() => this.focusScan()); },

                async openRegister() {
                    this.busy = true;
                    try {
                        const { data } = await this.request(this.config.urls.open, { method: 'POST', body: JSON.stringify({ opening_amount: this.parse(this.openingAmount) }) });
                        this.register = data; this.openingAmount = ''; this.modal = null;
                        this.showToast('Caixa aberto. Boas vendas!');
                        this.$nextTick(() => this.focusScan());
                    } catch (e) { this.showToast(e.message, true); }
                    finally { this.busy = false; }
                },

                get closingDiff() { return Math.round((this.parse(this.countedCash) - (this.register?.expected_cash_amount || 0)) * 100) / 100; },

                async closeRegister() {
                    if (this.cart.length && !confirm('Há uma venda em andamento. Fechar o caixa mesmo assim?')) return;
                    this.busy = true;
                    try {
                        const { data } = await this.request(this.config.urls.close, { method: 'POST', body: JSON.stringify({ counted_cash_amount: this.parse(this.countedCash), notes: this.closingNotes || null }) });
                        this.lastClosed = data; this.register = null; this.countedCash = ''; this.closingNotes = '';
                        this.clearSale();
                        this.modal = 'closed';
                    } catch (e) { this.showToast(e.message, true); }
                    finally { this.busy = false; }
                },

                showToast(message, isError = false) {
                    this.toast = { message, isError };
                    clearTimeout(this._toast);
                    this._toast = setTimeout(() => this.toast = null, isError ? 4500 : 2500);
                },

                onKey(e) {
                    if (this.loading) return;
                    if (this.modal) {
                        if (e.key === 'Escape') { e.preventDefault(); if (this.modal === 'success' || this.modal === 'closed') { this.modal = this.modal === 'closed' ? 'open' : null; this.focusScan(); } else this.closeModal(); }
                        if (e.key === 'Enter' && this.modal === 'success') { e.preventDefault(); this.modal = null; this.focusScan(); }
                        return;
                    }
                    const keys = { F5: 'cash', F6: 'pix', F8: 'debit', F9: 'credit', F10: 'favored' };
                    if (keys[e.key]) { e.preventDefault(); this.choosePayment(keys[e.key]); return; }
                    if (e.key === 'F2') { e.preventDefault(); this.finish(); return; }
                    if (e.key === 'F4') { e.preventDefault(); this.removeLast(); return; }
                    if (e.key === 'F7') { e.preventDefault(); this.$refs.discount && this.$refs.discount.focus(); return; }
                    if (e.key === 'Escape') {
                        e.preventDefault();
                        if (this.suggestions.length) { this.suggestions = []; return; }
                        if (this.cart.length && confirm('Cancelar a venda atual?')) this.clearSale();
                        else this.focusScan();
                    }
                },
            };
        };
    </script>

    <div class="pos" x-data="posApp(@js($posConfig))" x-cloak>
        {{-- Barra superior --}}
        <header class="pos-top">
            <div class="pos-brand">
                <div class="pos-logo" x-text="config.companyName.charAt(0).toUpperCase()"></div>
                <div style="min-width:0">
                    <h1 x-text="config.companyName"></h1>
                    <p>Frente de Caixa · <span x-text="config.operatorName"></span></p>
                </div>
            </div>
            <div class="pos-spacer"></div>
            <template x-if="register">
                <span class="pos-pill ok"><span class="pos-dot"></span>
                    Caixa aberto · <span x-text="register.sales_count + (register.sales_count === 1 ? ' venda' : ' vendas')"></span> · <b x-text="money(register.sales_total)"></b>
                </span>
            </template>
            <template x-if="!register && !loading">
                <span class="pos-pill off"><span class="pos-dot"></span>Caixa fechado</span>
            </template>
            <button type="button" class="pos-btn" x-show="register" @click="openModal('close')">Fechar caixa</button>
            <button type="button" class="pos-btn" x-show="!register && !loading" @click="openModal('open')">Abrir caixa</button>
            <a class="pos-btn" :href="config.exitUrl" style="text-decoration:none">Sair</a>
        </header>

        <div class="pos-main">
            {{-- Esquerda: leitor + carrinho --}}
            <section class="pos-left">
                <div class="pos-scan">
                    <div class="pos-scan-box">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M3 5v14M7 5v14M11 5v14M14 5v14M18 5v14M21 5v14"/></svg>
                        <span class="pos-qty-chip" x-show="pendingQty > 1" x-text="pendingQty + ' ×'"></span>
                        <input x-ref="scan" type="text" autocomplete="off" spellcheck="false"
                               placeholder="Bipe o código de barras ou digite o nome do produto"
                               x-model="query" @input="onScanInput()" @keydown="onScanKey($event)">
                    </div>
                    <div class="pos-suggest" x-show="suggestions.length" @click.outside="suggestions = []">
                        <template x-for="(p, i) in suggestions" :key="p.uuid">
                            <button type="button" :class="{ active: i === activeSuggestion }" @click="add(p)" @mouseenter="activeSuggestion = i">
                                <span class="name" x-text="p.name"></span>
                                <span class="meta" x-text="(p.barcode || 'sem código') + ' · estoque ' + p.stock"></span>
                                <span class="price" x-text="money(p.price)"></span>
                            </button>
                        </template>
                    </div>
                </div>

                <div class="pos-cart" x-ref="cart">
                    <div class="pos-cart-head" x-show="cart.length">
                        <span>#</span><span>Produto</span><span>Qtd.</span><span class="r">Unitário</span><span class="r">Total</span><span></span>
                    </div>
                    <template x-for="(line, i) in cart" :key="line.uuid">
                        <div class="pos-line" :class="{ flash: flashUuid === line.uuid }">
                            <span class="idx" x-text="i + 1"></span>
                            <div style="min-width:0">
                                <div class="pname" x-text="line.name"></div>
                                <div class="pcode" x-text="line.barcode || 'sem código de barras'"></div>
                                <div class="warn" x-show="line.quantity > line.stock" x-text="'Estoque no sistema: ' + line.stock"></div>
                            </div>
                            <div class="pos-stepper">
                                <button type="button" @click="line.quantity > 1 ? line.quantity-- : remove(line)">−</button>
                                <input type="text" inputmode="numeric" :value="line.quantity" @change="setQty(line, $event.target.value)" @keydown.enter.prevent="setQty(line, $event.target.value); focusScan()">
                                <button type="button" @click="line.quantity++">+</button>
                            </div>
                            <span class="r" x-text="money(unitPrice(line))"></span>
                            <span class="r" style="font-weight:700;color:#fff" x-text="money(unitPrice(line) * line.quantity)"></span>
                            <button type="button" class="pos-remove" title="Remover" @click="remove(line)">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
                            </button>
                        </div>
                    </template>
                    <div class="pos-empty" x-show="!cart.length">
                        <div class="icon">
                            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/></svg>
                        </div>
                        <strong>Caixa livre</strong>
                        <span>Bipe um produto para começar a venda.<br>Para vender várias unidades, digite <b style="color:#a1a1aa">3*</b> antes de bipar.</span>
                    </div>
                </div>

                <div class="pos-hints">
                    <span><span class="pos-kbd">F2</span> Finalizar</span>
                    <span><span class="pos-kbd">F4</span> Remover último</span>
                    <span><span class="pos-kbd">F7</span> Desconto</span>
                    <span><span class="pos-kbd">Esc</span> Cancelar venda</span>
                    <span><span class="pos-kbd">↑ ↓</span> Escolher na busca</span>
                </div>
            </section>

            {{-- Direita: total + pagamento --}}
            <aside class="pos-right">
                <div class="pos-total">
                    <div class="label">Total da venda</div>
                    <div class="value" x-text="money(total)"></div>
                    <div class="sub"><span><b x-text="itemsCount"></b> <span x-text="itemsCount === 1 ? 'item' : 'itens'"></span></span><span>Subtotal <b x-text="money(subtotal)"></b></span></div>
                    <div class="sub" x-show="discountValue > 0"><span>Desconto</span><b style="color:#fda4af" x-text="'− ' + money(discountValue)"></b></div>
                </div>

                <div class="pos-panel">
                    <div>
                        <p class="pos-section-title">Forma de pagamento</p>
                        <div class="pos-pay">
                            <template x-for="m in paymentMethods" :key="m.key">
                                <button type="button" :class="{ on: payment === m.key }" @click="choosePayment(m.key)">
                                    <span class="t"><span x-text="m.label.replace('Cartão de ', '')"></span><span class="pos-kbd" x-text="{ cash: 'F5', pix: 'F6', debit: 'F8', credit: 'F9', favored: 'F10' }[m.key]"></span></span>
                                    <span class="d" x-text="{ cash: 'Calcula o troco', pix: 'QR ou chave da loja', debit: 'Na maquininha', credit: 'Na maquininha', favored: 'Lança na conta do cliente' }[m.key]"></span>
                                </button>
                            </template>
                        </div>
                    </div>

                    <div x-show="payment === 'cash'" class="pos-field">
                        <label>Valor recebido</label>
                        <input x-ref="received" class="pos-input" inputmode="decimal" placeholder="Valor exato" x-model="received" @keydown.enter.prevent="finish()">
                        <div class="pos-quick">
                            <template x-for="v in quickCash" :key="v"><button type="button" @click="received = String(v)" x-text="money(v)"></button></template>
                        </div>
                        <div class="pos-change" :class="{ short: change < 0 }" style="margin-top:10px" x-show="cart.length">
                            <span x-text="change < 0 ? 'Falta' : 'Troco'"></span>
                            <b x-text="money(Math.abs(change))"></b>
                        </div>
                    </div>

                    <div x-show="payment === 'favored'" class="pos-field">
                        <label>Cliente do fiado</label>
                        <template x-if="client">
                            <div class="pos-client-chosen"><span x-text="client.name"></span><button type="button" class="pos-btn" style="padding:4px 10px" @click="client = null">Trocar</button></div>
                        </template>
                        <div x-show="!client">
                            <input x-ref="clientSearch" class="pos-input" style="font-size:15px" placeholder="Nome do cliente" x-model="clientQuery" @input="searchClients()">
                            <div class="pos-client-list" x-show="clientResults.length">
                                <template x-for="c in clientResults" :key="c.uuid">
                                    <button type="button" @click="pickClient(c)" x-text="c.name + (c.phone ? ' · ' + c.phone : '')"></button>
                                </template>
                            </div>
                            <p style="font-size:11px;color:#71717a;margin:6px 0 0">Escolha um cliente cadastrado ou só digite o nome.</p>
                        </div>
                    </div>

                    <div class="pos-field" x-show="settings.allow_discount">
                        <label>Desconto (R$) <span style="color:#6b6b76" x-text="'· até ' + money(maxDiscount)"></span></label>
                        <input x-ref="discount" class="pos-input" style="font-size:15px" inputmode="decimal" placeholder="0,00" x-model="discount" @keydown.enter.prevent="focusScan()">
                        <p x-show="discountValue > maxDiscount + 0.001" style="font-size:12px;color:#fda4af;margin:6px 0 0">Desconto acima do limite configurado.</p>
                    </div>

                    <div class="pos-error" x-show="error" x-text="error"></div>
                    <div class="pos-error" x-show="needsRegister && !loading">Abra o caixa para começar a vender.</div>
                </div>

                <div class="pos-actions">
                    <button type="button" class="pos-btn primary pos-finish" :disabled="!canFinish" @click="finish()">
                        <span x-text="busy ? 'Registrando…' : 'Finalizar venda'"></span><span class="pos-kbd">F2</span>
                    </button>
                    <button type="button" class="pos-btn danger" x-show="cart.length" @click="confirm('Cancelar a venda atual?') && clearSale()">Cancelar venda <span class="pos-kbd">Esc</span></button>
                </div>
            </aside>
        </div>

        {{-- Abrir caixa --}}
        <div class="pos-modal-bg" x-show="modal === 'open'" x-transition.opacity>
            <form class="pos-modal" @submit.prevent="openRegister()">
                <h2>Abrir caixa</h2>
                <p class="lead">Informe quanto há de troco na gaveta para começar o dia.</p>
                <div class="pos-field">
                    <label>Troco inicial (R$)</label>
                    <input x-ref="openInput" class="pos-input" inputmode="decimal" placeholder="0,00" x-model="openingAmount">
                </div>
                <div class="foot">
                    <a class="pos-btn" :href="config.exitUrl" style="text-decoration:none">Voltar</a>
                    <button type="submit" class="pos-btn primary" :disabled="busy">Abrir caixa</button>
                </div>
            </form>
        </div>

        {{-- Fechar caixa --}}
        <div class="pos-modal-bg" x-show="modal === 'close'" x-transition.opacity>
            <form class="pos-modal" @submit.prevent="closeRegister()" x-show="register">
                <h2>Fechar caixa</h2>
                <p class="lead">Conte o dinheiro da gaveta e informe o valor abaixo.</p>
                <div class="rows">
                    <div><span>Troco inicial</span><b x-text="money(register?.opening_amount)"></b></div>
                    <template x-for="m in paymentMethods" :key="m.key">
                        <div><span x-text="m.label"></span><b x-text="money(register?.totals_by_payment_method?.[m.key])"></b></div>
                    </template>
                    <div><span>Vendas</span><b x-text="register?.sales_count"></b></div>
                    <div style="border-bottom:0"><span style="color:#fff;font-weight:700">Dinheiro esperado na gaveta</span><b style="color:#6ee7b7" x-text="money(register?.expected_cash_amount)"></b></div>
                </div>
                <div class="pos-field">
                    <label>Dinheiro contado (R$)</label>
                    <input x-ref="closeInput" class="pos-input" inputmode="decimal" placeholder="0,00" x-model="countedCash">
                </div>
                <div class="pos-diff" :class="Math.abs(closingDiff) < 0.01 ? 'ok' : 'bad'" x-show="countedCash !== ''">
                    <span x-text="Math.abs(closingDiff) < 0.01 ? 'Caixa batendo' : (closingDiff > 0 ? 'Sobra' : 'Falta')"></span>
                    <b x-text="money(Math.abs(closingDiff))"></b>
                </div>
                <div class="pos-field" style="margin-top:12px">
                    <label>Observação (opcional)</label>
                    <input class="pos-input" style="font-size:14px" maxlength="500" x-model="closingNotes" placeholder="Ex.: sangria de R$ 200 para o cofre">
                </div>
                <div class="foot">
                    <button type="button" class="pos-btn" @click="closeModal()">Voltar</button>
                    <button type="submit" class="pos-btn primary" :disabled="busy || countedCash === ''">Fechar caixa</button>
                </div>
            </form>
        </div>

        {{-- Caixa fechado (resumo) --}}
        <div class="pos-modal-bg" x-show="modal === 'closed'" x-transition.opacity>
            <div class="pos-modal pos-success">
                <div class="check"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M20 6 9 17l-5-5"/></svg></div>
                <h2>Caixa fechado</h2>
                <p class="lead" x-text="lastClosed ? (lastClosed.sales_count + ' vendas · ' + money(lastClosed.sales_total)) : ''"></p>
                <div class="pos-diff" :class="lastClosed && Math.abs(lastClosed.difference_amount) < 0.01 ? 'ok' : 'bad'" x-show="lastClosed">
                    <span x-text="lastClosed && Math.abs(lastClosed.difference_amount) < 0.01 ? 'Caixa batendo' : (lastClosed && lastClosed.difference_amount > 0 ? 'Sobra' : 'Falta')"></span>
                    <b x-text="money(Math.abs(lastClosed?.difference_amount || 0))"></b>
                </div>
                <div class="foot">
                    <a class="pos-btn" :href="config.registersUrl" style="text-decoration:none">Ver caixas</a>
                    <button type="button" class="pos-btn primary" @click="modal = 'open'">Abrir novo caixa</button>
                </div>
            </div>
        </div>

        {{-- Venda concluída --}}
        <div class="pos-modal-bg" x-show="modal === 'success'" x-transition.opacity @click.self="modal = null; focusScan()">
            <div class="pos-modal pos-success">
                <div class="check"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M20 6 9 17l-5-5"/></svg></div>
                <h2>Venda registrada</h2>
                <p class="lead" x-text="lastSale ? ('Venda #' + lastSale.number + ' · ' + money(lastSale.total_amount)) : ''"></p>
                <template x-if="lastSale && lastSale.change_amount !== null && lastSale.change_amount > 0">
                    <div><div style="font-size:13px;color:#a1a1aa">Troco</div><div class="change" x-text="money(lastSale.change_amount)"></div></div>
                </template>
                <div class="foot">
                    <button type="button" class="pos-btn" @click="printReceipt()">Imprimir cupom</button>
                    <button type="button" class="pos-btn primary" @click="modal = null; focusScan()">Próxima venda <span class="pos-kbd">Enter</span></button>
                </div>
            </div>
        </div>

        <div class="pos-toast" :class="{ error: toast?.isError }" x-show="toast" x-transition x-text="toast?.message"></div>
    </div>
</x-filament-panels::page>
