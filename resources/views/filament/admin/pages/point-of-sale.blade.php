@php
    $tenant = \Filament\Facades\Filament::getTenant();
    $posConfig = [
        'companyName' => $tenant->name,
        'operatorName' => auth()->user()->name,
        'csrf' => csrf_token(),
        'exitUrl' => \App\Filament\Admin\Pages\Dashboard::getUrl(tenant: $tenant),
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
    {{-- PDV operado só pelo teclado, no padrão dos caixas de supermercado:
         uma linha de comando sempre focada e teclas de função para cada ação.
         Como no Painel de Pedidos, o CSS é escopado em .pos-* (o Tailwind cru
         não existe no CSS compilado do Filament). --}}
    <style>
        .pos { position: fixed; inset: 0; z-index: 1000; display: grid; grid-template-rows: auto 1fr auto; background: #0b0b0e; color: #f4f4f5; font-family: inherit; }
        .pos * { box-sizing: border-box; }
        .pos-top { display: flex; align-items: center; gap: 14px; padding: 10px 20px; background: #111115; border-bottom: 1px solid #1e1e24; }
        .pos-logo { width: 34px; height: 34px; border-radius: 9px; background: linear-gradient(135deg, #10b981, #0ea5e9); display: grid; place-items: center; font-weight: 800; color: #04120d; }
        .pos-top h1 { margin: 0; font-size: 15px; font-weight: 700; }
        .pos-top p { margin: 0; font-size: 12px; color: #8b8b96; }
        .pos-spacer { flex: 1; }
        .pos-status { font-size: 13px; font-weight: 800; letter-spacing: .12em; padding: 7px 14px; border-radius: 8px; }
        .pos-status.free { background: rgba(16,185,129,.12); color: #34d399; }
        .pos-status.sale { background: rgba(59,130,246,.14); color: #93c5fd; }
        .pos-status.pay { background: rgba(245,158,11,.14); color: #fcd34d; }
        .pos-status.closed { background: rgba(244,63,94,.12); color: #fda4af; }
        .pos-meta { font-size: 12px; color: #a1a1aa; text-align: right; line-height: 1.4; }
        .pos-meta b { color: #e4e4e7; }
        .pos-clock { font-size: 20px; font-weight: 700; font-variant-numeric: tabular-nums; color: #e4e4e7; }

        .pos-body { display: grid; grid-template-columns: minmax(0, 1fr) 420px; min-height: 0; }
        .pos-left { display: flex; flex-direction: column; min-height: 0; padding: 16px 20px; gap: 14px; }
        .pos-last { border-radius: 14px; background: #121217; border: 1px solid #1e1e24; padding: 16px 20px; min-height: 92px; display: flex; flex-direction: column; justify-content: center; }
        .pos-last .lbl { font-size: 11px; letter-spacing: .12em; text-transform: uppercase; color: #6b6b76; }
        .pos-last .name { font-size: 26px; font-weight: 800; color: #fff; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pos-last .calc { font-size: 18px; color: #a7f3d0; margin-top: 2px; font-variant-numeric: tabular-nums; }
        .pos-last.free .name { color: #34d399; }
        .pos-last.closed .name { color: #fda4af; }
        .pos-list { flex: 1; min-height: 0; overflow-y: auto; border-radius: 14px; background: #0f0f13; border: 1px solid #1e1e24; font-variant-numeric: tabular-nums; }
        .pos-row { display: grid; grid-template-columns: 52px minmax(0, 1fr) 90px 110px 120px; gap: 10px; align-items: center; padding: 9px 18px; border-bottom: 1px solid #18181d; font-size: 15px; }
        .pos-row.head { position: sticky; top: 0; background: #0f0f13; font-size: 11px; letter-spacing: .1em; text-transform: uppercase; color: #6b6b76; z-index: 1; }
        .pos-row .n { color: #6b6b76; font-weight: 700; }
        .pos-row .d { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #f4f4f5; }
        .pos-row .c { font-size: 11px; color: #6b6b76; }
        .pos-row.cancel .d, .pos-row.cancel .v { text-decoration: line-through; color: #71717a; }
        .pos-row.cancel .n, .pos-row.cancel .c { color: #fb7185; }
        .pos-row.hl { background: rgba(244,63,94,.14); }
        .pos-row.new { animation: pos-new .8s ease-out; }
        @keyframes pos-new { from { background: rgba(16,185,129,.2); } to { background: transparent; } }
        .r { text-align: right; }
        .pos-empty { height: calc(100% - 40px); display: grid; place-items: center; text-align: center; color: #52525b; font-size: 14px; line-height: 1.6; }

        .pos-right { border-left: 1px solid #1e1e24; background: #111115; display: flex; flex-direction: column; min-height: 0; }
        .pos-total { padding: 18px 22px; border-bottom: 1px solid #1e1e24; }
        .pos-total .lbl { font-size: 12px; letter-spacing: .14em; color: #8b8b96; }
        .pos-total .val { font-size: 54px; font-weight: 800; letter-spacing: -.02em; line-height: 1.05; font-variant-numeric: tabular-nums; }
        .pos-total .sub { display: flex; justify-content: space-between; font-size: 13px; color: #a1a1aa; margin-top: 8px; }
        .pos-total .sub b { color: #e4e4e7; font-variant-numeric: tabular-nums; }
        .pos-side { flex: 1; overflow-y: auto; padding: 16px 22px; display: flex; flex-direction: column; gap: 14px; }
        .pos-h { font-size: 11px; letter-spacing: .12em; text-transform: uppercase; color: #6b6b76; margin: 0 0 8px; }
        .pos-keys { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; }
        .pos-key { display: flex; align-items: center; gap: 8px; font-size: 13px; color: #d4d4d8; padding: 7px 9px; border-radius: 8px; background: #16161b; }
        .pos-kbd { min-width: 34px; text-align: center; font-size: 11px; font-weight: 800; padding: 3px 6px; border-radius: 5px; background: #26262e; color: #e4e4e7; border-bottom: 2px solid #3a3a44; white-space: nowrap; }
        .pos-pay-list { display: flex; flex-direction: column; gap: 6px; }
        .pos-pay-opt { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 10px; background: #16161b; border: 1.5px solid transparent; font-size: 15px; }
        .pos-pay-opt.on { border-color: #f59e0b; background: rgba(245,158,11,.08); }
        .pos-pay-opt .num { width: 28px; height: 28px; display: grid; place-items: center; border-radius: 7px; background: #26262e; font-weight: 800; border-bottom: 2px solid #3a3a44; }
        .pos-paid { display: flex; justify-content: space-between; font-size: 15px; padding: 6px 0; border-bottom: 1px dashed #26262e; font-variant-numeric: tabular-nums; }
        .pos-big { display: flex; justify-content: space-between; align-items: baseline; padding: 12px 14px; border-radius: 12px; font-variant-numeric: tabular-nums; }
        .pos-big span { font-size: 13px; letter-spacing: .1em; text-transform: uppercase; }
        .pos-big b { font-size: 30px; }
        .pos-big.due { background: rgba(245,158,11,.1); color: #fcd34d; }
        .pos-big.change { background: rgba(16,185,129,.1); color: #6ee7b7; }
        .pos-info { display: flex; justify-content: space-between; font-size: 14px; color: #d4d4d8; padding: 5px 0; }
        .pos-info b { color: #fff; font-variant-numeric: tabular-nums; }
        .pos-price { border-radius: 12px; background: rgba(59,130,246,.1); border: 1px solid rgba(59,130,246,.3); padding: 14px; }
        .pos-price .name { font-size: 16px; font-weight: 700; }
        .pos-price .value { font-size: 34px; font-weight: 800; color: #93c5fd; font-variant-numeric: tabular-nums; }

        .pos-cmd { border-top: 1px solid #1e1e24; background: #111115; padding: 12px 20px 14px; display: grid; grid-template-columns: minmax(0, 1fr) 420px; gap: 20px; align-items: end; position: relative; }
        .pos-prompt { font-size: 12px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: #34d399; margin-bottom: 6px; }
        .pos-cmd.pay .pos-prompt { color: #fcd34d; }
        .pos-cmd.warn .pos-prompt { color: #fda4af; }
        .pos-input { width: 100%; font-size: 30px; font-weight: 700; font-variant-numeric: tabular-nums; background: #0b0b0e; color: #fff; border: 2px solid #10b981; border-radius: 12px; padding: 10px 16px; outline: none; letter-spacing: .02em; }
        .pos-input::placeholder { color: #3f3f46; }
        .pos-cmd.pay .pos-input { border-color: #f59e0b; }
        .pos-cmd.warn .pos-input { border-color: #f43f5e; }
        .pos-hint { font-size: 12px; color: #8b8b96; margin-top: 6px; min-height: 16px; }
        .pos-msg { font-size: 15px; font-weight: 600; padding: 12px 14px; border-radius: 10px; min-height: 52px; display: flex; align-items: center; }
        .pos-msg.ok { background: rgba(16,185,129,.1); color: #6ee7b7; }
        .pos-msg.err { background: rgba(244,63,94,.14); color: #fecdd3; }
        .pos-msg.info { background: #16161b; color: #a1a1aa; }
        .pos-results { position: absolute; left: 20px; right: 460px; bottom: calc(100% + 6px); background: #16161b; border: 1px solid #2a2a32; border-radius: 12px; box-shadow: 0 -16px 40px rgba(0,0,0,.5); max-height: 50vh; overflow-y: auto; }
        .pos-results > div { display: grid; grid-template-columns: 28px minmax(0, 1fr) 170px 110px; gap: 10px; padding: 10px 14px; font-size: 15px; border-bottom: 1px solid #202027; }
        .pos-results > div.on { background: #1f2a26; }
        .pos-results .meta { font-size: 12px; color: #8b8b96; }

        .pos-overlay { position: fixed; inset: 0; z-index: 1100; background: rgba(5,5,8,.82); display: grid; place-items: center; padding: 20px; }
        .pos-card { width: 100%; max-width: 520px; background: #15151a; border: 1px solid #2a2a32; border-radius: 18px; padding: 26px; text-align: center; }
        .pos-card h2 { margin: 0; font-size: 20px; }
        .pos-card .huge { font-size: 64px; font-weight: 800; color: #6ee7b7; font-variant-numeric: tabular-nums; margin: 8px 0; }
        .pos-card p { color: #a1a1aa; margin: 6px 0; font-size: 14px; }
        .pos-help { max-width: 760px; text-align: left; }
        [x-cloak] { display: none !important; }
        /* A ajuda guiada do painel não se aplica ao PDV. */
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
                methods: [],
                lines: [],
                seq: 0,
                mode: 'sale',
                input: '',
                results: [],
                active: 0,
                message: null,
                discount: 0,
                client: null,
                clientName: '',
                payments: [],
                payMethod: null,
                priceInfo: null,
                highlight: null,
                lastSale: null,
                lastClosed: null,
                overlay: null,
                busy: false,
                now: new Date(),
                _returnTo: null,
                _qty: null,

                async init() {
                    setInterval(() => this.now = new Date(), 15000);
                    window.addEventListener('keydown', (e) => this.onKey(e), true);
                    window.addEventListener('beforeunload', (e) => { if (this.activeLines.length) { e.preventDefault(); e.returnValue = ''; } });
                    document.addEventListener('mouseup', () => setTimeout(() => this.focus(), 0));
                    await this.loadState();
                    this.loading = false;
                    this.focus();
                },

                // ---------- utilidades ----------
                money(v) { return brl.format(Number(v || 0)); },
                num(v) {
                    let s = String(v ?? '').trim().replace(/[^\d,.]/g, '');
                    if (!s) return null;
                    if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
                    const n = parseFloat(s);
                    return isNaN(n) ? null : Math.round(n * 100) / 100;
                },
                focus() { this.$nextTick(() => this.$refs.cmd && this.$refs.cmd.focus()); },
                say(text, kind = 'info') { this.message = { text, kind }; },
                beep(ok = true) {
                    if (!this.settings.beep_on_scan) return;
                    try {
                        audio = audio || new (window.AudioContext || window.webkitAudioContext)();
                        const o = audio.createOscillator(); const g = audio.createGain();
                        o.type = 'square'; o.frequency.value = ok ? 1250 : 200; g.gain.value = 0.05;
                        o.connect(g); g.connect(audio.destination); o.start(); o.stop(audio.currentTime + (ok ? 0.07 : 0.3));
                    } catch (e) {}
                },
                async request(url, options = {}) {
                    const res = await fetch(url, { credentials: 'same-origin', ...options, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.config.csrf } });
                    const body = await res.json().catch(() => ({}));
                    if (!res.ok) {
                        const first = body.errors ? Object.values(body.errors)[0] : null;
                        throw new Error((Array.isArray(first) ? first[0] : first) || body.message || 'Erro de comunicação. Tente de novo.');
                    }
                    return body;
                },
                methodLabel(key) { return (this.methods.find(m => m.key === key) || {}).label || key; },

                // ---------- totais ----------
                get activeLines() { return this.lines.filter(l => !l.canceled); },
                get isFavored() { return this.payments.some(p => p.method === 'favored'); },
                unit(l) { return this.isFavored && l.favored_price ? l.favored_price : l.price; },
                get itemsCount() { return this.activeLines.reduce((s, l) => s + l.quantity, 0); },
                get subtotal() { return Math.round(this.activeLines.reduce((s, l) => s + this.unit(l) * l.quantity, 0) * 100) / 100; },
                get total() { return Math.max(0, Math.round((this.subtotal - this.discount) * 100) / 100); },
                get paid() { return Math.round(this.payments.reduce((s, p) => s + p.amount, 0) * 100) / 100; },
                get remaining() { return Math.round((this.total - this.paid) * 100) / 100; },
                get lastLine() { return this.activeLines[this.activeLines.length - 1] || null; },
                get needsRegister() { return !this.register && this.settings.require_open_register; },
                get status() {
                    if (this.needsRegister) return ['CAIXA FECHADO', 'closed'];
                    if (this.mode === 'pay' || this.mode === 'payAmount') return ['PAGAMENTO', 'pay'];
                    return this.activeLines.length ? ['VENDA EM ANDAMENTO', 'sale'] : ['CAIXA LIVRE', 'free'];
                },

                // ---------- o que a linha de comando está pedindo ----------
                get prompt() {
                    return {
                        open: 'Troco inicial para abrir o caixa',
                        sale: 'Código do produto  ·  quantidade*código',
                        search: 'Buscar produto pelo nome',
                        price: 'Consulta de preço — bipe ou digite o código',
                        cancelItem: 'Número do item a cancelar',
                        discount: 'Desconto na venda (valor ou %)',
                        client: 'Cliente do fiado (nome)',
                        pay: 'Forma de pagamento (1 a ' + this.methods.length + ')',
                        payAmount: 'Valor em ' + this.methodLabel(this.payMethod),
                        confirmCancel: 'Cancelar a venda inteira?',
                        menu: 'Menu do caixa',
                        close: 'Dinheiro contado na gaveta',
                    }[this.mode];
                },
                get hint() {
                    return {
                        open: 'Digite o valor e Enter',
                        sale: this.activeLines.length ? 'F10 ou + vai para o pagamento  ·  F4 ou − cancela item  ·  F1 ajuda' : 'Bipe o produto  ·  3*código lança 3 unidades  ·  F1 ajuda',
                        search: '↑ ↓ escolhe  ·  Enter lança  ·  Esc volta',
                        price: 'Enter consulta  ·  Esc volta (não lança na venda)',
                        cancelItem: 'Enter sem número cancela o último item  ·  Esc volta',
                        discount: 'Ex.: 5 ou 5,50 ou 10%  ·  0 tira o desconto  ·  Esc volta',
                        client: '↑ ↓ escolhe um cadastrado  ·  Enter usa o nome digitado  ·  Esc volta',
                        pay: 'Tecle o número da forma  ·  Backspace tira o último pagamento  ·  Esc volta aos itens',
                        payAmount: 'Enter sem valor = ' + this.money(Math.max(this.remaining, 0)) + '  ·  Esc volta',
                        confirmCancel: 'Enter = SIM, cancelar  ·  Esc = NÃO, continuar a venda',
                        menu: '1 Fechar caixa  ·  2 Reimprimir último cupom  ·  3 Sair do PDV  ·  Esc volta',
                        close: 'Esperado: ' + this.money(this.register?.expected_cash_amount) + '  ·  Enter fecha  ·  Esc volta',
                    }[this.mode];
                },
                get placeholder() {
                    if (this.mode === 'payAmount') return this.money(Math.max(this.remaining, 0));
                    if (this.mode === 'confirmCancel') return 'Enter = SIM  ·  Esc = NÃO';
                    if (this.mode === 'menu') return '1 · 2 · 3';
                    if (this.mode === 'pay') return this.methods.map((m, i) => (i + 1) + ' ' + m.label.replace('Cartão de ', '')).join('  ·  ');
                    return '';
                },
                go(mode) {
                    this.mode = mode; this.input = ''; this.results = []; this.active = 0; this.highlight = null;
                    if (mode !== 'price') this.priceInfo = null;
                    if (['search', 'price', 'cancelItem', 'discount', 'client', 'menu', 'close'].includes(mode)) this.message = null;
                    this.focus();
                },

                async loadState() {
                    try {
                        const { data } = await this.request(this.config.urls.state);
                        this.register = data.register; this.settings = data.settings; this.methods = data.payment_methods;
                        if (this.needsRegister) { this.go('open'); this.say('Caixa fechado. Informe o troco inicial para começar.', 'info'); }
                        else this.say('Caixa livre.', 'ok');
                    } catch (e) { this.say(e.message, 'err'); }
                },

                // ---------- teclado ----------
                onKey(e) {
                    if (this.loading) return;
                    const k = e.key;

                    if (this.overlay) {
                        e.preventDefault();
                        if (this.overlay === 'help') { if (['Escape', 'F1', 'Enter'].includes(k)) this.overlay = null; }
                        else if (this.overlay === 'done') { if (k === 'F7') { this.reprint(); return; } this.overlay = null; if (/^\d$/.test(k)) this.input = k; }
                        else if (this.overlay === 'closed') { this.overlay = null; this.go('open'); }
                        this.focus();
                        return;
                    }

                    if (/^F\d{1,2}$/.test(k)) e.preventDefault();
                    if (k === 'F1') { this.overlay = 'help'; return; }
                    if (k === 'F7') { this.reprint(); return; }
                    if (this.busy) { e.preventDefault(); return; }
                    if (this.mode === 'open') { if (k === 'Enter') { e.preventDefault(); this.submit(); } return; }

                    const empty = this.input.trim() === '';
                    const editing = ['sale', 'search', 'price', 'cancelItem', 'discount', 'client'].includes(this.mode);

                    if (editing) {
                        if (k === 'F2') return this.go('price');
                        if (k === 'F3') return this.go('search');
                        if (k === 'F4') return this.startCancelItem();
                        if (k === 'F5') return this.activeLines.length ? this.go('confirmCancel') : null;
                        if (k === 'F6') return this.activeLines.length ? this.go('discount') : this.say('Lance um item antes do desconto.', 'err');
                        if (k === 'F8') { this._returnTo = null; return this.go('client'); }
                        if (k === 'F9') return this.activeLines.length ? this.say('Finalize ou cancele a venda antes de abrir o menu.', 'err') : this.go('menu');
                        if (k === 'F10') return this.startPayment();
                    }
                    if (this.mode === 'sale' && empty && k === '+') { e.preventDefault(); return this.startPayment(); }
                    if (this.mode === 'sale' && empty && k === '-') { e.preventDefault(); return this.startCancelItem(); }

                    if (this.mode === 'pay') {
                        if (k === 'Tab') return;
                        e.preventDefault();
                        if (k === 'Escape') { this.payments = []; this.payMethod = null; this.go('sale'); this.say('Pagamento cancelado. Continue lançando itens.', 'info'); return; }
                        if (k === 'Backspace') { if (this.payments.pop()) this.say('Último pagamento removido. Falta ' + this.money(this.remaining) + '.', 'info'); return; }
                        if (/^[1-9]$/.test(k)) this.choose(parseInt(k, 10) - 1);
                        return;
                    }
                    if (this.mode === 'confirmCancel') {
                        e.preventDefault();
                        if (k === 'Enter') { this.reset(); this.say('Venda cancelada.', 'info'); }
                        if (k === 'Escape') this.go('sale');
                        return;
                    }
                    if (this.mode === 'menu') {
                        e.preventDefault();
                        if (k === '1') { if (this.register) this.go('close'); else this.go('open'); }
                        if (k === '2') { this.reprint(); this.go('sale'); }
                        if (k === '3') window.location.href = this.config.exitUrl;
                        if (k === 'Escape') this.go('sale');
                        return;
                    }
                    if ((this.mode === 'search' || this.mode === 'client') && this.results.length && (k === 'ArrowDown' || k === 'ArrowUp')) {
                        e.preventDefault();
                        const n = this.results.length;
                        this.active = (this.active + (k === 'ArrowDown' ? 1 : n - 1)) % n;
                        return;
                    }
                    if (k === 'Escape') {
                        e.preventDefault();
                        if (this.mode === 'payAmount') { this.payMethod = null; this.go('pay'); return; }
                        if (this.mode === 'client' && this._returnTo === 'pay') { this._returnTo = null; this.go('pay'); return; }
                        if (this.mode !== 'sale') { this._qty = null; this.go('sale'); return; }
                        this.input = '';
                        return;
                    }
                    if (k === 'Enter') { e.preventDefault(); this.submit(); }
                },

                onInput() {
                    if (this.mode === 'search' || this.mode === 'client') {
                        clearTimeout(this._t);
                        const q = this.input.trim();
                        if (q.length < 2) { this.results = []; return; }
                        this._t = setTimeout(() => this.lookup(q), 200);
                    }
                    if (this.mode === 'cancelItem') {
                        const n = parseInt(this.input, 10);
                        this.highlight = isNaN(n) ? (this.lastLine && this.lastLine.n) : n;
                    }
                },

                async lookup(q) {
                    try {
                        const url = this.mode === 'client' ? this.config.urls.clients : this.config.urls.products;
                        const res = await this.request(url + '?q=' + encodeURIComponent(q));
                        if (q !== this.input.trim()) return;
                        this.results = res.data; this.active = 0;
                    } catch (e) { this.say(e.message, 'err'); }
                },

                // ---------- Enter em cada modo ----------
                submit() {
                    const raw = this.input.trim();
                    switch (this.mode) {
                        case 'open': return this.openRegister(raw);
                        case 'sale': return raw ? this.scan(raw) : null;
                        case 'search':
                            if (this.results[this.active]) { const p = this.results[this.active]; const q = this._qty || 1; this._qty = null; this.go('sale'); this.addLine(p, q); }
                            return;
                        case 'price': return raw ? this.checkPrice(raw) : this.go('sale');
                        case 'cancelItem': return this.cancelItem(raw);
                        case 'discount': return this.applyDiscount(raw);
                        case 'client': return this.pickClient(raw);
                        case 'payAmount': return this.addPayment(raw);
                        case 'close': return this.closeRegister(raw);
                    }
                },

                async scan(raw) {
                    let qty = 1; let code = raw;
                    const m = raw.match(/^(\d{1,4})\s*[*xX]\s*(.*)$/);
                    if (m) { qty = parseInt(m[1], 10); code = m[2].trim(); }
                    if (qty < 1) { this.say('Quantidade inválida.', 'err'); return; }
                    if (this.needsRegister) { this.say('Abra o caixa antes de vender.', 'err'); return; }
                    if (!code) { this._qty = qty; this.go('search'); this.say(qty + ' unidades: busque o produto pelo nome.', 'info'); return; }
                    this.input = '';
                    try {
                        const res = await this.request(this.config.urls.products + '?q=' + encodeURIComponent(code));
                        const exact = res.exact ? res.data[0] : (res.data.length === 1 ? res.data[0] : null);
                        if (exact) { this.addLine(exact, qty); return; }
                        if (res.data.length > 1) { this._qty = qty; this.mode = 'search'; this.input = code; this.results = res.data; this.active = 0; this.say('Mais de um produto encontrado: escolha com ↑ ↓ e Enter.', 'info'); return; }
                        this.beep(false); this.say('Produto não encontrado: ' + code, 'err');
                    } catch (e) { this.beep(false); this.say(e.message, 'err'); }
                },

                addLine(p, qty) {
                    const n = ++this.seq;
                    this.lines.push({ n, uuid: p.uuid, name: p.name, barcode: p.barcode, price: p.price, favored_price: p.favored_price, stock: p.stock, quantity: qty, canceled: false, fresh: true });
                    setTimeout(() => { const l = this.lines.find(x => x.n === n); if (l) l.fresh = false; }, 800);
                    const total = this.activeLines.filter(l => l.uuid === p.uuid).reduce((s, l) => s + l.quantity, 0);
                    if (total > p.stock) this.say('Atenção: o estoque do sistema para "' + p.name + '" é ' + p.stock + '.', 'err');
                    else this.say('Item ' + n + ' registrado.', 'ok');
                    this.beep(true);
                    this.$nextTick(() => { const el = this.$refs.list; if (el) el.scrollTop = el.scrollHeight; });
                },

                async checkPrice(code) {
                    this.input = '';
                    try {
                        const res = await this.request(this.config.urls.products + '?q=' + encodeURIComponent(code));
                        const p = res.data[0];
                        if (!p) { this.priceInfo = null; this.say('Produto não encontrado: ' + code, 'err'); return; }
                        this.priceInfo = p; this.say('Consulta de preço — nada foi lançado na venda.', 'info');
                    } catch (e) { this.say(e.message, 'err'); }
                },

                startCancelItem() {
                    if (!this.activeLines.length) { this.say('Não há itens para cancelar.', 'err'); return; }
                    this.go('cancelItem'); this.highlight = this.lastLine.n;
                },
                cancelItem(raw) {
                    const n = raw ? parseInt(raw, 10) : this.lastLine?.n;
                    const line = this.lines.find(l => l.n === n && !l.canceled);
                    if (!line) { this.say('Item ' + raw + ' não existe ou já foi cancelado.', 'err'); this.input = ''; return; }
                    line.canceled = true;
                    if (this.discount > this.subtotal) this.discount = 0;
                    this.go('sale');
                    this.say('Item ' + n + ' cancelado: ' + line.name, 'info');
                },

                applyDiscount(raw) {
                    let value;
                    if (raw.endsWith('%')) { const pct = this.num(raw.slice(0, -1)); value = pct === null ? null : Math.round(this.subtotal * pct) / 100; }
                    else value = raw === '' ? 0 : this.num(raw);
                    if (value === null || value < 0) { this.say('Valor de desconto inválido.', 'err'); return; }
                    const max = this.settings.allow_discount ? Math.round(this.subtotal * (this.settings.max_discount_percent || 0)) / 100 : 0;
                    if (value > max + 0.001) { this.say('Desconto acima do permitido (máximo ' + this.money(max) + ').', 'err'); this.input = ''; return; }
                    this.discount = value;
                    this.go('sale');
                    this.say(value ? 'Desconto de ' + this.money(value) + ' aplicado.' : 'Desconto removido.', 'info');
                },

                pickClient(raw) {
                    const back = this._returnTo; this._returnTo = null;
                    if (this.results.length && this.results[this.active]) { this.client = this.results[this.active]; this.clientName = ''; }
                    else if (raw) { this.client = null; this.clientName = raw; }
                    else { this.client = null; this.clientName = ''; this.go(back === 'pay' ? 'pay' : 'sale'); this.say('Cliente removido.', 'info'); return; }
                    const name = this.client ? this.client.name : this.clientName;
                    if (back === 'pay') { this.go('pay'); this.choose(this.methods.findIndex(m => m.key === 'favored')); return; }
                    this.go('sale'); this.say('Cliente: ' + name, 'ok');
                },

                // ---------- pagamento ----------
                startPayment() {
                    if (!this.activeLines.length) { this.say('Nenhum item na venda.', 'err'); return; }
                    if (this.needsRegister) { this.say('Abra o caixa antes de vender.', 'err'); return; }
                    this.payments = []; this.payMethod = null; this.go('pay');
                    this.say('Total ' + this.money(this.total) + '. Tecle a forma de pagamento.', 'info');
                },
                choose(index) {
                    const m = this.methods[index];
                    if (!m) return;
                    if (m.key === 'favored') {
                        if (this.payments.length) { this.say('Fiado não pode ser combinado com outra forma.', 'err'); return; }
                        if (!this.client && !this.clientName) { this._returnTo = 'pay'; this.go('client'); this.say('Informe o cliente do fiado.', 'info'); return; }
                        this.payments = [{ method: 'favored', amount: this.total }];
                        return this.finish();
                    }
                    this.payMethod = m.key; this.go('payAmount');
                },
                addPayment(raw) {
                    const rest = Math.max(this.remaining, 0);
                    const amount = raw === '' ? rest : this.num(raw);
                    if (amount === null || amount <= 0) { this.say('Valor inválido.', 'err'); this.input = ''; return; }
                    if (this.payMethod !== 'cash' && amount > rest + 0.001) { this.say('Só dinheiro pode passar do total (troco).', 'err'); this.input = ''; return; }
                    this.payments.push({ method: this.payMethod, amount });
                    this.payMethod = null;
                    if (this.remaining <= 0.001) return this.finish();
                    this.go('pay'); this.say('Falta ' + this.money(this.remaining) + '. Tecle a próxima forma.', 'info');
                },

                async finish() {
                    this.busy = true; this.say('Registrando a venda…', 'info');
                    try {
                        const items = {};
                        this.activeLines.forEach(l => items[l.uuid] = (items[l.uuid] || 0) + l.quantity);
                        const payload = {
                            items: Object.entries(items).map(([product, quantity]) => ({ product, quantity })),
                            payments: this.payments,
                            discount_amount: this.discount || null,
                            client: this.client ? this.client.uuid : null,
                            client_name: !this.client && this.clientName ? this.clientName : null,
                        };
                        const { data } = await this.request(this.config.urls.sell, { method: 'POST', body: JSON.stringify(payload) });
                        this.register = data.register; this.lastSale = data.order;
                        this.reset();
                        this.overlay = 'done';
                        this.say('Venda #' + data.order.number + ' registrada. Caixa livre.', 'ok');
                        if (this.settings.auto_print_receipt) this.reprint();
                    } catch (e) {
                        this.beep(false); this.say(e.message, 'err');
                        this.payments = []; this.payMethod = null; this.mode = 'pay'; this.input = '';
                    } finally { this.busy = false; this.focus(); }
                },

                reset() {
                    this.lines = []; this.seq = 0; this.discount = 0; this.client = null; this.clientName = '';
                    this.payments = []; this.payMethod = null; this.go('sale');
                },
                reprint() {
                    if (!this.lastSale) { this.say('Nenhuma venda para reimprimir.', 'err'); return; }
                    window.open(this.lastSale.receipt_url + '?print=1', 'cupom', 'width=420,height=720');
                },

                // ---------- caixa ----------
                async openRegister(raw) {
                    const amount = raw === '' ? 0 : this.num(raw);
                    if (amount === null) { this.say('Valor inválido.', 'err'); return; }
                    this.busy = true;
                    try {
                        const { data } = await this.request(this.config.urls.open, { method: 'POST', body: JSON.stringify({ opening_amount: amount }) });
                        this.register = data; this.go('sale'); this.say('Caixa aberto com ' + this.money(amount) + '. Caixa livre.', 'ok');
                    } catch (e) { this.say(e.message, 'err'); }
                    finally { this.busy = false; this.focus(); }
                },
                async closeRegister(raw) {
                    const counted = this.num(raw);
                    if (counted === null) { this.say('Informe o valor contado (0 se não houver dinheiro).', 'err'); return; }
                    this.busy = true;
                    try {
                        const { data } = await this.request(this.config.urls.close, { method: 'POST', body: JSON.stringify({ counted_cash_amount: counted }) });
                        this.lastClosed = data; this.register = null; this.overlay = 'closed'; this.input = '';
                    } catch (e) { this.say(e.message, 'err'); }
                    finally { this.busy = false; this.focus(); }
                },
            };
        };
    </script>

    <div class="pos" x-data="posApp(@js($posConfig))" x-cloak>
        <header class="pos-top">
            <div class="pos-logo" x-text="config.companyName.charAt(0).toUpperCase()"></div>
            <div>
                <h1 x-text="config.companyName"></h1>
                <p>Operador: <span x-text="config.operatorName"></span></p>
            </div>
            <div class="pos-spacer"></div>
            <div class="pos-status" :class="status[1]" x-text="status[0]"></div>
            <div class="pos-meta" x-show="register">
                Caixa aberto · <b x-text="register?.sales_count"></b> vendas<br>
                <b x-text="money(register?.sales_total)"></b> vendido
            </div>
            <div class="pos-clock" x-text="now.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })"></div>
        </header>

        <div class="pos-body">
            <section class="pos-left">
                <div class="pos-last" :class="{ free: !lastLine && !needsRegister, closed: !lastLine && needsRegister }">
                    <template x-if="lastLine">
                        <div>
                            <div class="lbl" x-text="'Item ' + String(lastLine.n).padStart(3, '0')"></div>
                            <div class="name" x-text="lastLine.name"></div>
                            <div class="calc" x-text="lastLine.quantity + ' × ' + money(unit(lastLine)) + ' = ' + money(unit(lastLine) * lastLine.quantity)"></div>
                        </div>
                    </template>
                    <template x-if="!lastLine">
                        <div><div class="lbl">Próximo cliente</div><div class="name" x-text="needsRegister ? 'Caixa fechado' : 'Caixa livre'"></div></div>
                    </template>
                </div>

                <div class="pos-list" x-ref="list">
                    <div class="pos-row head"><span>Item</span><span>Descrição</span><span class="r">Qtd.</span><span class="r">Unitário</span><span class="r">Total</span></div>
                    <template x-for="l in lines" :key="l.n">
                        <div class="pos-row" :class="{ cancel: l.canceled, hl: highlight === l.n && !l.canceled, new: l.fresh }">
                            <span class="n" x-text="String(l.n).padStart(3, '0')"></span>
                            <div style="min-width:0"><div class="d" x-text="l.name"></div><div class="c" x-text="l.canceled ? 'ITEM CANCELADO' : (l.barcode || '')"></div></div>
                            <span class="r v" x-text="l.quantity"></span>
                            <span class="r v" x-text="money(unit(l))"></span>
                            <span class="r v" style="font-weight:700" x-text="money(unit(l) * l.quantity)"></span>
                        </div>
                    </template>
                    <div class="pos-empty" x-show="!lines.length"><div>Nenhum item na venda.<br>Bipe um produto ou tecle <b>F1</b> para ver as teclas.</div></div>
                </div>
            </section>

            <aside class="pos-right">
                <div class="pos-total">
                    <div class="lbl">TOTAL</div>
                    <div class="val" x-text="money(total)"></div>
                    <div class="sub"><span><b x-text="itemsCount"></b> itens</span><span>Subtotal <b x-text="money(subtotal)"></b></span></div>
                    <div class="sub" x-show="discount > 0"><span>Desconto</span><b style="color:#fda4af" x-text="'− ' + money(discount)"></b></div>
                    <div class="sub" x-show="client || clientName"><span>Cliente</span><b x-text="client ? client.name : clientName"></b></div>
                </div>

                <div class="pos-side">
                    <template x-if="mode === 'pay' || mode === 'payAmount'">
                        <div style="display:flex;flex-direction:column;gap:12px">
                            <div>
                                <p class="pos-h">Formas de pagamento</p>
                                <div class="pos-pay-list">
                                    <template x-for="(m, i) in methods" :key="m.key">
                                        <div class="pos-pay-opt" :class="{ on: payMethod === m.key }"><span class="num" x-text="i + 1"></span><span x-text="m.label"></span></div>
                                    </template>
                                </div>
                            </div>
                            <div x-show="payments.length">
                                <p class="pos-h">Recebido</p>
                                <template x-for="(p, i) in payments" :key="i">
                                    <div class="pos-paid"><span x-text="methodLabel(p.method)"></span><b x-text="money(p.amount)"></b></div>
                                </template>
                            </div>
                            <div class="pos-big due" x-show="remaining > 0.001"><span>Falta</span><b x-text="money(remaining)"></b></div>
                            <div class="pos-big change" x-show="remaining < -0.001"><span>Troco</span><b x-text="money(-remaining)"></b></div>
                        </div>
                    </template>

                    <template x-if="mode === 'price' && priceInfo">
                        <div class="pos-price">
                            <div class="name" x-text="priceInfo.name"></div>
                            <div class="value" x-text="money(priceInfo.price)"></div>
                            <div style="font-size:12px;color:#a1a1aa" x-text="(priceInfo.barcode || 'sem código') + ' · estoque ' + priceInfo.stock + (priceInfo.favored_price ? ' · fiado ' + money(priceInfo.favored_price) : '')"></div>
                        </div>
                    </template>

                    <template x-if="mode === 'close' && register">
                        <div>
                            <p class="pos-h">Fechamento do caixa</p>
                            <div class="pos-info"><span>Troco inicial</span><b x-text="money(register.opening_amount)"></b></div>
                            <template x-for="m in methods" :key="m.key">
                                <div class="pos-info"><span x-text="m.label"></span><b x-text="money(register.totals_by_payment_method?.[m.key])"></b></div>
                            </template>
                            <div class="pos-info"><span>Vendas</span><b x-text="register.sales_count"></b></div>
                            <div class="pos-big due" style="margin-top:10px"><span>Esperado na gaveta</span><b x-text="money(register.expected_cash_amount)"></b></div>
                        </div>
                    </template>

                    <template x-if="!['pay', 'payAmount', 'close'].includes(mode) && !(mode === 'price' && priceInfo)">
                        <div>
                            <p class="pos-h">Teclas</p>
                            <div class="pos-keys">
                                <div class="pos-key"><span class="pos-kbd">F2</span>Consultar preço</div>
                                <div class="pos-key"><span class="pos-kbd">F3</span>Buscar por nome</div>
                                <div class="pos-key"><span class="pos-kbd">F4 −</span>Cancelar item</div>
                                <div class="pos-key"><span class="pos-kbd">F5</span>Cancelar venda</div>
                                <div class="pos-key"><span class="pos-kbd">F6</span>Desconto</div>
                                <div class="pos-key"><span class="pos-kbd">F7</span>Reimprimir cupom</div>
                                <div class="pos-key"><span class="pos-kbd">F8</span>Cliente (fiado)</div>
                                <div class="pos-key"><span class="pos-kbd">F9</span>Menu do caixa</div>
                                <div class="pos-key"><span class="pos-kbd">F10 +</span>Pagamento</div>
                                <div class="pos-key"><span class="pos-kbd">F1</span>Ajuda</div>
                            </div>
                        </div>
                    </template>
                </div>
            </aside>
        </div>

        <footer class="pos-cmd" :class="{ pay: mode === 'pay' || mode === 'payAmount', warn: mode === 'confirmCancel' || mode === 'cancelItem' }">
            <div class="pos-results" x-show="results.length && (mode === 'search' || mode === 'client')">
                <template x-for="(r, i) in results" :key="r.uuid">
                    <div :class="{ on: i === active }">
                        <span style="color:#6b6b76" x-text="i + 1"></span>
                        <span x-text="r.name"></span>
                        <span class="meta" x-text="mode === 'client' ? (r.phone || '') : ((r.barcode || 'sem código') + ' · est. ' + r.stock)"></span>
                        <span class="r" style="font-weight:700;color:#6ee7b7" x-text="mode === 'client' ? '' : money(r.price)"></span>
                    </div>
                </template>
            </div>
            <div>
                <div class="pos-prompt" x-text="prompt"></div>
                <input x-ref="cmd" class="pos-input" type="text" autocomplete="off" spellcheck="false"
                       x-model="input" @input="onInput()" @blur="setTimeout(() => focus(), 50)"
                       :readonly="['pay', 'confirmCancel', 'menu'].includes(mode) || busy"
                       :placeholder="placeholder">
                <div class="pos-hint" x-text="hint"></div>
            </div>
            <div class="pos-msg" :class="message?.kind || 'info'" x-text="message?.text || ''"></div>
        </footer>

        <div class="pos-overlay" x-show="overlay === 'done'">
            <div class="pos-card">
                <h2 x-text="lastSale ? 'Venda #' + lastSale.number + ' · ' + money(lastSale.total_amount) : ''"></h2>
                <template x-if="lastSale && lastSale.change_amount > 0">
                    <div><p>TROCO</p><div class="huge" x-text="money(lastSale.change_amount)"></div></div>
                </template>
                <template x-if="!(lastSale && lastSale.change_amount > 0)">
                    <div class="huge" style="font-size:40px">Obrigado!</div>
                </template>
                <p>Qualquer tecla para a próxima venda  ·  F7 reimprime o cupom</p>
            </div>
        </div>

        <div class="pos-overlay" x-show="overlay === 'closed'">
            <div class="pos-card">
                <h2>Caixa fechado</h2>
                <p x-text="lastClosed ? lastClosed.sales_count + ' vendas · ' + money(lastClosed.sales_total) : ''"></p>
                <div class="huge" :style="lastClosed && Math.abs(lastClosed.difference_amount) >= 0.01 ? 'color:#fda4af;font-size:44px' : 'font-size:44px'"
                     x-text="lastClosed ? (Math.abs(lastClosed.difference_amount) < 0.01 ? 'Caixa OK' : (lastClosed.difference_amount > 0 ? 'Sobra ' : 'Falta ') + money(Math.abs(lastClosed.difference_amount))) : ''"></div>
                <p>Qualquer tecla para continuar</p>
            </div>
        </div>

        <div class="pos-overlay" x-show="overlay === 'help'">
            <div class="pos-card pos-help">
                <h2 style="margin-bottom:14px">Teclas do caixa</h2>
                <div class="pos-keys">
                    <div class="pos-key"><span class="pos-kbd">Enter</span>Lança o código digitado ou bipado</div>
                    <div class="pos-key"><span class="pos-kbd">3*</span>3*código lança 3 unidades</div>
                    <div class="pos-key"><span class="pos-kbd">F2</span>Consulta preço sem lançar</div>
                    <div class="pos-key"><span class="pos-kbd">F3</span>Busca produto pelo nome</div>
                    <div class="pos-key"><span class="pos-kbd">F4 −</span>Cancela item pelo número</div>
                    <div class="pos-key"><span class="pos-kbd">F5</span>Cancela a venda inteira</div>
                    <div class="pos-key"><span class="pos-kbd">F6</span>Desconto (valor ou 10%)</div>
                    <div class="pos-key"><span class="pos-kbd">F7</span>Reimprime o último cupom</div>
                    <div class="pos-key"><span class="pos-kbd">F8</span>Identifica o cliente (fiado)</div>
                    <div class="pos-key"><span class="pos-kbd">F9</span>Menu: fechar caixa, sair</div>
                    <div class="pos-key"><span class="pos-kbd">F10 +</span>Vai para o pagamento</div>
                    <div class="pos-key"><span class="pos-kbd">1–5</span>No pagamento: escolhe a forma</div>
                    <div class="pos-key"><span class="pos-kbd">Bksp</span>No pagamento: tira o último</div>
                    <div class="pos-key"><span class="pos-kbd">Esc</span>Volta / sai da função</div>
                </div>
                <p style="margin-top:14px;text-align:center">Dá para pagar em mais de uma forma: depois do primeiro valor, tecle a próxima.<br>Esc ou F1 fecha esta ajuda.</p>
            </div>
        </div>
    </div>
</x-filament-panels::page>
