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
            'movement' => route('admin.pos.register.movement', $tenant->uuid),
            'cancel' => route('admin.pos.cancel', $tenant->uuid),
            'sell' => route('admin.pos.sell', $tenant->uuid),
            'pix' => route('admin.pos.pix', $tenant->uuid),
            'manager' => route('admin.pos.manager', $tenant->uuid),
        ],
        // Quem só tem o caixa (nenhuma tela do painel) sai do sistema pelo "7 Sair".
        'exitLogout' => ! auth()->user()->hasPanelAccessIn($tenant),
        // Venda em andamento guardada no navegador (sobrevive a recarregar a página), por loja e pessoa.
        'draftKey' => 'comere_pos_draft_'.$tenant->uuid.'_'.auth()->id(),
        'logoutUrl' => filament()->getLogoutUrl(),
    ];
@endphp

<x-filament-panels::page>
    {{-- PDV operado só pelo teclado, no padrão dos caixas de supermercado:
         uma linha de comando sempre focada e teclas de função para cada ação.
         Como no Painel de Pedidos, o CSS é escopado em .pos-* (o Tailwind cru
         não existe no CSS compilado do Filament). --}}
    <style>
        .pos { --bg:#0b0b0e;--panel:#111115;--card:#121217;--list:#0f0f13;--modal:#15151a;--chip:#16161b;--row-line:#18181d;--line:#1e1e24;--line2:#202027;--select:#1f2a26;--kbd:#26262e;--line3:#2a2a32;--kbd-edge:#3a3a44;--placeholder:#3f3f46;--faint:#52525b;--dim:#6b6b76;--dim2:#71717a;--muted:#8b8b96;--muted2:#a1a1aa;--text2:#d4d4d8;--text1:#e4e4e7;--text:#f4f4f5;--strong:#fff;--green:#34d399;--green2:#6ee7b7;--green3:#a7f3d0;--blue:#93c5fd;--amber:#fcd34d;--red:#fda4af;--red2:#fecdd3;--red3:#fb7185; position: fixed; inset: 0; z-index: 1000; display: grid; grid-template-rows: auto 1fr auto; background: var(--bg); color: var(--text); font-family: inherit; }
        .pos.light { --bg:#eef0f3;--panel:#ffffff;--card:#ffffff;--list:#ffffff;--modal:#ffffff;--chip:#f4f4f5;--row-line:#f1f1f3;--line:#e4e4e7;--line2:#ececef;--select:#d1fae5;--kbd:#e4e4e7;--line3:#d4d4d8;--kbd-edge:#a1a1aa;--placeholder:#a1a1aa;--faint:#a1a1aa;--dim:#71717a;--dim2:#a1a1aa;--muted:#52525b;--muted2:#52525b;--text2:#3f3f46;--text1:#27272a;--text:#18181b;--strong:#09090b;--green:#047857;--green2:#047857;--green3:#065f46;--blue:#1d4ed8;--amber:#b45309;--red:#be123c;--red2:#9f1239;--red3:#e11d48; }
        .pos.light .pos-overlay { background: rgba(24,24,27,.45); }
        .pos.light .pos-results, .pos.light .pos-card { box-shadow: 0 20px 50px rgba(0,0,0,.18); }
        .pos.light .pos-msg.ok { background: #ecfdf5; }
        .pos.light .pos-msg.err { background: #fff1f2; }
        .pos.light .pos-big.due, .pos.light .pos-pay-opt.on { background: #fffbeb; }
        .pos.light .pos-big.change { background: #ecfdf5; }
        .pos.light .pos-price { background: #eff6ff; }
        .pos.light .pos-input { background: #fff; }
        .pos.light .pos-row.hl { background: #ffe4e6; }
        .pos * { box-sizing: border-box; }
        .pos-top { display: flex; align-items: center; gap: 14px; padding: 10px 20px; background: var(--panel); border-bottom: 1px solid var(--line); }
        .pos-logo { width: 34px; height: 34px; border-radius: 9px; background: linear-gradient(135deg, #10b981, #0ea5e9); display: grid; place-items: center; font-weight: 800; color: #04120d; }
        .pos-top h1 { margin: 0; font-size: 15px; font-weight: 700; }
        .pos-top p { margin: 0; font-size: 12px; color: var(--muted); }
        .pos-spacer { flex: 1; }
        .pos-status { font-size: 13px; font-weight: 800; letter-spacing: .12em; padding: 7px 14px; border-radius: 8px; }
        .pos-status.free { background: rgba(16,185,129,.12); color: var(--green); }
        .pos-status.sale { background: rgba(59,130,246,.14); color: var(--blue); }
        .pos-status.pay { background: rgba(245,158,11,.14); color: var(--amber); }
        .pos-status.closed { background: rgba(244,63,94,.12); color: var(--red); }
        .pos-meta { font-size: 12px; color: var(--muted2); text-align: right; line-height: 1.4; }
        .pos-meta b { color: var(--text1); }
        .pos-clock { font-size: 20px; font-weight: 700; font-variant-numeric: tabular-nums; color: var(--text1); }

        .pos-body { display: grid; grid-template-columns: minmax(0, 1fr) 420px; min-height: 0; }
        .pos-left { display: flex; flex-direction: column; min-height: 0; padding: 16px 20px; gap: 14px; }
        .pos-last { border-radius: 14px; background: var(--card); border: 1px solid var(--line); padding: 16px 20px; min-height: 92px; display: flex; flex-direction: column; justify-content: center; }
        .pos-last .lbl { font-size: 11px; letter-spacing: .12em; text-transform: uppercase; color: var(--dim); }
        .pos-last .name { font-size: 26px; font-weight: 800; color: var(--strong); margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .pos-last .calc { font-size: 18px; color: var(--green3); margin-top: 2px; font-variant-numeric: tabular-nums; }
        .pos-last.free .name { color: var(--green); }
        .pos-last.closed .name { color: var(--red); }
        .pos-list { flex: 1; min-height: 0; overflow-y: auto; border-radius: 14px; background: var(--list); border: 1px solid var(--line); font-variant-numeric: tabular-nums; }
        .pos-row { display: grid; grid-template-columns: 52px minmax(0, 1fr) 90px 110px 120px; gap: 10px; align-items: center; padding: 9px 18px; border-bottom: 1px solid var(--row-line); font-size: 15px; }
        .pos-row.head { position: sticky; top: 0; background: var(--list); font-size: 11px; letter-spacing: .1em; text-transform: uppercase; color: var(--dim); z-index: 1; }
        .pos-row .n { color: var(--dim); font-weight: 700; }
        .pos-row .d { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--text); }
        .pos-row .c { font-size: 11px; color: var(--dim); }
        .pos-row.cancel .d, .pos-row.cancel .v { text-decoration: line-through; color: var(--dim2); }
        .pos-row.cancel .n, .pos-row.cancel .c { color: var(--red3); }
        .pos-row.hl { background: rgba(244,63,94,.14); }
        .pos-row.new { animation: pos-new .8s ease-out; }
        @keyframes pos-new { from { background: rgba(16,185,129,.2); } to { background: transparent; } }
        .r { text-align: right; }
        .pos-empty { height: calc(100% - 40px); display: grid; place-items: center; text-align: center; color: var(--faint); font-size: 14px; line-height: 1.6; }

        .pos-right { border-left: 1px solid var(--line); background: var(--panel); display: flex; flex-direction: column; min-height: 0; }
        .pos-total { padding: 18px 22px; border-bottom: 1px solid var(--line); }
        .pos-total .lbl { font-size: 12px; letter-spacing: .14em; color: var(--muted); }
        .pos-total .val { font-size: 54px; font-weight: 800; letter-spacing: -.02em; line-height: 1.05; font-variant-numeric: tabular-nums; }
        .pos-total .sub { display: flex; justify-content: space-between; font-size: 13px; color: var(--muted2); margin-top: 8px; }
        .pos-total .sub b { color: var(--text1); font-variant-numeric: tabular-nums; }
        .pos-side { flex: 1; overflow-y: auto; padding: 16px 22px; display: flex; flex-direction: column; gap: 14px; }
        .pos-h { font-size: 11px; letter-spacing: .12em; text-transform: uppercase; color: var(--dim); margin: 0 0 8px; }
        .pos-keys { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; }
        .pos-key { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--text2); padding: 7px 9px; border-radius: 8px; background: var(--chip); }
        .pos-kbd { min-width: 34px; text-align: center; font-size: 11px; font-weight: 800; padding: 3px 6px; border-radius: 5px; background: var(--kbd); color: var(--text1); border-bottom: 2px solid var(--kbd-edge); white-space: nowrap; }
        .pos-pay-list { display: flex; flex-direction: column; gap: 6px; }
        .pos-pay-opt { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border-radius: 10px; background: var(--chip); border: 1.5px solid transparent; font-size: 15px; }
        .pos-pay-opt.on { border-color: #f59e0b; background: rgba(245,158,11,.08); }
        .pos-pay-opt .num { width: 28px; height: 28px; display: grid; place-items: center; border-radius: 7px; background: var(--kbd); font-weight: 800; border-bottom: 2px solid var(--kbd-edge); }
        .pos-paid { display: flex; justify-content: space-between; font-size: 15px; padding: 6px 0; border-bottom: 1px dashed var(--kbd); font-variant-numeric: tabular-nums; }
        .pos-big { display: flex; justify-content: space-between; align-items: baseline; padding: 12px 14px; border-radius: 12px; font-variant-numeric: tabular-nums; }
        .pos-big span { font-size: 13px; letter-spacing: .1em; text-transform: uppercase; }
        .pos-big b { font-size: 30px; }
        .pos-big.due { background: rgba(245,158,11,.1); color: var(--amber); }
        .pos-big.change { background: rgba(16,185,129,.1); color: var(--green2); }
        .pos-info { display: flex; justify-content: space-between; font-size: 14px; color: var(--text2); padding: 5px 0; }
        .pos-info b { color: var(--strong); font-variant-numeric: tabular-nums; }
        .pos-price { border-radius: 12px; background: rgba(59,130,246,.1); border: 1px solid rgba(59,130,246,.3); padding: 14px; }
        .pos-price .name { font-size: 16px; font-weight: 700; }
        .pos-price .value { font-size: 34px; font-weight: 800; color: var(--blue); font-variant-numeric: tabular-nums; }

        .pos-cmd { border-top: 1px solid var(--line); background: var(--panel); padding: 12px 20px 14px; display: grid; grid-template-columns: minmax(0, 1fr) 420px; gap: 20px; align-items: end; position: relative; }
        .pos-prompt { font-size: 12px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: var(--green); margin-bottom: 6px; }
        .pos-cmd.pay .pos-prompt { color: var(--amber); }
        .pos-cmd.warn .pos-prompt { color: var(--red); }
        .pos-input { width: 100%; font-size: 30px; font-weight: 700; font-variant-numeric: tabular-nums; background: var(--bg); color: var(--strong); border: 2px solid #10b981; border-radius: 12px; padding: 10px 16px; outline: none; letter-spacing: .02em; }
        .pos-input::placeholder { color: var(--placeholder); }
        .pos-cmd.pay .pos-input { border-color: #f59e0b; }
        .pos-cmd.warn .pos-input { border-color: #f43f5e; }
        .pos-hint { font-size: 12px; color: var(--muted); margin-top: 6px; min-height: 16px; }
        .pos-msg { font-size: 15px; font-weight: 600; padding: 12px 14px; border-radius: 10px; min-height: 52px; display: flex; align-items: center; }
        .pos-msg.ok { background: rgba(16,185,129,.1); color: var(--green2); }
        .pos-msg.err { background: rgba(244,63,94,.14); color: var(--red2); }
        .pos-msg.info { background: var(--chip); color: var(--muted2); }
        .pos-results { position: absolute; left: 20px; right: 460px; bottom: calc(100% + 6px); background: var(--chip); border: 1px solid var(--line3); border-radius: 12px; box-shadow: 0 -16px 40px rgba(0,0,0,.5); max-height: 50vh; overflow-y: auto; }
        .pos-results > div { display: grid; grid-template-columns: 28px minmax(0, 1fr) 170px 110px; gap: 10px; padding: 10px 14px; font-size: 15px; border-bottom: 1px solid var(--line2); }
        .pos-results > div.on { background: var(--select); }
        .pos-results .meta { font-size: 12px; color: var(--muted); }

        .pos-overlay { position: fixed; inset: 0; z-index: 1100; background: rgba(5,5,8,.82); display: grid; place-items: center; padding: 20px; }
        .pos-pix-qr { width: 300px; height: 300px; margin: 10px auto; background: #fff; border-radius: 12px; padding: 6px; }
        .pos-pix-qr svg { width: 100%; height: 100%; display: block; }
        .pos-pix-id { margin: 2px 0 10px; font-family: ui-monospace, monospace; font-size: 12px; opacity: .7; }
        .pos-card { width: 100%; max-width: 520px; background: var(--modal); border: 1px solid var(--line3); border-radius: 18px; padding: 26px; text-align: center; }
        .pos-card h2 { margin: 0; font-size: 20px; }
        .pos-card .huge { font-size: 64px; font-weight: 800; color: var(--green2); font-variant-numeric: tabular-nums; margin: 8px 0; }
        .pos-card p { color: var(--muted2); margin: 6px 0; font-size: 14px; }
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
                fiscal: { active: false, environment: null, pending: 0 },
                cpf: null,
                overlay: null,
                busy: false,
                now: new Date(),
                // Tema: o que o operador escolheu neste computador ou, na falta, o tema do painel.
                theme: (() => { try { return localStorage.getItem('comere_pos_theme'); } catch (e) { return null; } })()
                    || (document.documentElement.classList.contains('dark') ? 'dark' : 'light'),
                _returnTo: null,
                movType: null,
                movAmount: null,
                cancelNumber: null,
                _qty: null,
                _weighProduct: null,
                pixEnabled: false,
                cardBrands: {},
                pendingPay: null,
                pixQr: null,
                // Perfil de quem está no caixa (RBAC): o que faz direto e o que pede senha.
                operator: {},
                discountPin: null,
                _pinThen: null,
                _pinBack: 'sale',
                _pinWhy: '',
                // Quedas curtas de conexão (troca para o 4G, roteador reiniciando).
                online: true,
                saleUuid: null,
                pendingConfirm: false,
                _ping: null,
                _known: {},

                async init() {
                    setInterval(() => this.now = new Date(), 15000);
                    window.addEventListener('keydown', (e) => this.onKey(e), true);
                    window.addEventListener('beforeunload', (e) => { if (this.activeLines.length) { e.preventDefault(); e.returnValue = ''; } });
                    document.addEventListener('mouseup', () => setTimeout(() => this.focus(), 0));
                    window.addEventListener('offline', () => this.lostConnection());
                    window.addEventListener('online', () => this.checkConnection());
                    await this.loadState();
                    this.restoreDraft();
                    // Guarda a venda em andamento a cada mudança.
                    Alpine.effect(() => this.saveDraft());
                    this.loading = false;
                    this.focus();
                },

                // ---------- quedas de conexão ----------
                newUuid() {
                    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
                    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
                        const r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
                    });
                },
                saveDraft() {
                    const draft = {
                        lines: this.lines, seq: this.seq, discount: this.discount, client: this.client, clientName: this.clientName,
                        cpf: this.cpf, payments: this.payments, saleUuid: this.saleUuid, pendingConfirm: this.pendingConfirm, savedAt: Date.now(),
                    };
                    try {
                        if (!draft.lines.length && !draft.pendingConfirm) localStorage.removeItem(this.config.draftKey);
                        else localStorage.setItem(this.config.draftKey, JSON.stringify(draft));
                    } catch (e) {}
                },
                restoreDraft() {
                    let draft = null;
                    try { draft = JSON.parse(localStorage.getItem(this.config.draftKey) || 'null'); } catch (e) {}
                    // Venda esquecida de outro dia não volta.
                    if (!draft || !draft.lines || !draft.lines.length || Date.now() - (draft.savedAt || 0) > 12 * 3600 * 1000) return;
                    Object.assign(this, {
                        lines: draft.lines, seq: draft.seq || draft.lines.length, discount: draft.discount || 0, client: draft.client || null,
                        clientName: draft.clientName || '', cpf: draft.cpf || null, payments: draft.payments || [],
                        saleUuid: draft.saleUuid || null, pendingConfirm: !!draft.pendingConfirm,
                    });
                    if (this.pendingConfirm) {
                        this.mode = 'pay';
                        this.say('A última venda pode já ter sido registrada antes da página fechar. Aperte Enter para conferir e concluir.', 'err');
                    } else {
                        this.say('Venda em andamento recuperada (' + this.activeLines.length + ' itens).', 'info');
                    }
                },
                knownProduct(code) {
                    if (this._known[code]) return this._known[code];
                    const l = this.lines.find(x => !x.label && x.barcode === code);
                    return l ? { uuid: l.uuid, name: l.name, barcode: l.barcode, unit_type: l.unit_type, price: l.price, favored_price: l.favored_price, stock: l.stock } : null;
                },
                lostConnection() {
                    if (this.online) this.say('Sem conexão com o servidor. A venda continua na tela; tente de novo em instantes.', 'err');
                    this.online = false;
                    if (!this._ping) this._ping = setInterval(() => this.checkConnection(), 5000);
                },
                async checkConnection() {
                    try {
                        await fetch(this.config.urls.state, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' });
                        clearInterval(this._ping); this._ping = null;
                        if (!this.online) {
                            this.online = true;
                            this.say(this.pendingConfirm ? 'Conexão de volta. Aperte Enter para concluir a venda.' : 'Conexão de volta.', 'ok');
                        }
                    } catch (e) { this.online = false; }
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
                    let res;
                    try {
                        res = await fetch(url, { credentials: 'same-origin', ...options, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.config.csrf } });
                    } catch (e) {
                        // Nem chegou ao servidor (ou a resposta se perdeu no caminho).
                        this.lostConnection();
                        const err = new Error('Sem conexão com o servidor.'); err.network = true; throw err;
                    }
                    if (!this.online) { this.online = true; clearInterval(this._ping); this._ping = null; }
                    const body = await res.json().catch(() => ({}));
                    if (!res.ok) {
                        const first = body.errors ? (body.errors.manager_pin || Object.values(body.errors)[0]) : null;
                        const err = new Error((Array.isArray(first) ? first[0] : first) || body.message || 'Erro de comunicação. Tente de novo.');
                        // O servidor pede a senha de quem pode autorizar: o caixa pergunta e repete a ação.
                        err.needsPin = !!(body.errors && body.errors.manager_pin);
                        throw err;
                    }
                    return body;
                },
                methodLabel(key) { return (this.methods.find(m => m.key === key) || {}).label || key; },

                // ---------- totais ----------
                get activeLines() { return this.lines.filter(l => !l.canceled); },
                get isFavored() { return this.payments.some(p => p.method === 'favored'); },
                unit(l) { return this.isFavored && l.favored_price ? l.favored_price : l.price; },
                // Etiqueta com preço: o total é o da etiqueta (menos no fiado com preço próprio).
                lineTotal(l) {
                    if (l.fixedTotal != null && !(this.isFavored && l.favored_price)) return l.fixedTotal;
                    // Centavos × miligramas em inteiros, meio para cima — igual ao servidor (App\Support\Money).
                    return Math.round(Math.round(this.unit(l) * 100) * Math.round(l.quantity * 1000) / 1000) / 100;
                },
                round2(v) { return Math.round(Number((v * 100).toPrecision(15))) / 100; },
                isKg(l) { return l && l.unit_type === 'kg'; },
                get paying() { return ['cpf', 'pay', 'payAmount', 'cardBrand', 'cardNsu'].includes(this.mode); },
                qtyText(l) { return this.isKg(l) ? l.quantity.toLocaleString('pt-BR', { minimumFractionDigits: 3, maximumFractionDigits: 3 }) + ' kg' : String(l.quantity); },
                get itemsCount() { return this.activeLines.reduce((s, l) => s + (this.isKg(l) ? 1 : l.quantity), 0); },
                get subtotal() { return this.round2(this.activeLines.reduce((s, l) => s + this.lineTotal(l), 0)); },
                get total() { return Math.max(0, Math.round((this.subtotal - this.discount) * 100) / 100); },
                get paid() { return Math.round(this.payments.reduce((s, p) => s + p.amount, 0) * 100) / 100; },
                get remaining() { return Math.round((this.total - this.paid) * 100) / 100; },
                get lastLine() { return this.activeLines[this.activeLines.length - 1] || null; },
                get needsRegister() { return !this.register && this.settings.require_open_register; },
                get status() {
                    if (this.needsRegister) return ['CAIXA FECHADO', 'closed'];
                    if (this.paying) return ['PAGAMENTO', 'pay'];
                    return this.activeLines.length ? ['VENDA EM ANDAMENTO', 'sale'] : ['CAIXA LIVRE', 'free'];
                },

                // ---------- o que a linha de comando está pedindo ----------
                get prompt() {
                    if (this.pendingConfirm) return 'Venda enviada — confirmando';
                    return {
                        open: 'Troco inicial para abrir o caixa',
                        sale: 'Código do produto  ·  quantidade*código',
                        search: 'Buscar produto pelo nome',
                        price: 'Consulta de preço — bipe ou digite o código',
                        cancelItem: 'Número do item a cancelar',
                        discount: 'Desconto na venda (valor ou %)',
                        client: 'Cliente do fiado (nome)',
                        cpf: 'CPF na nota?',
                        cardBrand: 'Bandeira do cartão',
                        cardNsu: 'NSU / DOC do comprovante',
                        weight: 'Peso (kg) de ' + (this._weighProduct ? this._weighProduct.name : ''),
                        pay: 'Forma de pagamento (1 a ' + this.methods.length + ')',
                        payAmount: 'Valor em ' + this.methodLabel(this.payMethod),
                        confirmCancel: 'Cancelar a venda inteira?',
                        menu: 'Menu do caixa',
                        close: 'Dinheiro contado na gaveta',
                        movAmount: 'Valor ' + (this.movType === 'sangria' ? 'da sangria (retirada da gaveta)' : 'do suprimento (reforço de troco)'),
                        movReason: 'Motivo ' + (this.movType === 'sangria' ? 'da sangria' : 'do suprimento') + ' (opcional)',
                        cancelSale: 'Número da venda a cancelar',
                        cancelSaleReason: 'Motivo do cancelamento da venda #' + this.cancelNumber,
                        pin: 'Senha de quem autoriza',
                    }[this.mode];
                },
                get hint() {
                    if (this.pendingConfirm) return (this.online ? 'Conexão de volta' : 'Aguardando a conexão voltar') + '  ·  Enter confere e conclui a venda';
                    return {
                        open: 'Digite o valor e Enter',
                        sale: this.activeLines.length ? 'F10 ou + vai para o pagamento  ·  F4 ou − cancela item  ·  F1 ajuda' : 'Bipe o produto  ·  3*código lança 3 unidades  ·  F1 ajuda',
                        search: '↑ ↓ escolhe  ·  Enter lança  ·  Esc volta',
                        price: 'Enter consulta  ·  Esc volta (não lança na venda)',
                        cancelItem: 'Enter sem número cancela o último item  ·  Esc volta',
                        discount: 'Ex.: 5 ou 5,50 ou 10%  ·  0 tira o desconto  ·  Esc volta',
                        client: '↑ ↓ escolhe um cadastrado  ·  Enter usa o nome digitado  ·  Esc volta',
                        weight: 'Ex.: 0,350 = 350 g  ·  Enter lança  ·  Esc volta (ou bipe a etiqueta da balança)',
                        cardBrand: Object.values(this.cardBrands).map((b, i) => (i + 1) + ' ' + b).join('  ·  ') + '  ·  Enter pula',
                        cardNsu: 'Digite o NSU (ou DOC) do comprovante da maquininha  ·  Enter pula  ·  Esc volta',
                        cpf: 'Digite o CPF e Enter  ·  Enter vazio = sem CPF  ·  Esc volta aos itens',
                        pay: 'Tecle o número da forma  ·  Backspace tira o último pagamento  ·  Esc volta aos itens',
                        payAmount: 'Enter sem valor = ' + this.money(Math.max(this.remaining, 0)) + '  ·  Esc volta',
                        confirmCancel: 'Enter = SIM, cancelar  ·  Esc = NÃO, continuar a venda',
                        menu: '1 Fechar caixa  ·  2 Sangria  ·  3 Suprimento  ·  4 Cancelar venda finalizada  ·  5 Reimprimir cupom  ·  6 Tema  ·  7 Sair  ·  8 Leitura parcial do caixa  ·  Esc volta',
                        movAmount: (this.register?.expected_cash_amount != null ? 'Dinheiro na gaveta agora: ' + this.money(this.register.expected_cash_amount) + '  ·  ' : '') + 'Esc volta',
                        movReason: 'Ex.: depósito no banco, cofre, troco do dia  ·  Enter registra  ·  Esc volta',
                        cancelSale: (this.lastSale ? 'Enter sem número = última venda (#' + this.lastSale.number + ')  ·  ' : '') + 'Só vendas deste caixa  ·  Esc volta',
                        cancelSaleReason: 'Obrigatório  ·  o estoque volta e o fiado é desfeito  ·  Esc volta',
                        close: (this.register?.expected_cash_amount != null ? 'Esperado: ' + this.money(this.register.expected_cash_amount) : 'Conte todo o dinheiro da gaveta') + '  ·  Enter fecha  ·  Esc volta',
                        pin: 'Só números  ·  Enter confirma  ·  Esc volta sem autorizar',
                    }[this.mode];
                },
                get placeholder() {
                    if (this.pendingConfirm) return 'Enter para concluir';
                    if (this.mode === 'payAmount') return this.money(Math.max(this.remaining, 0));
                    if (this.mode === 'confirmCancel') return 'Enter = SIM  ·  Esc = NÃO';
                    if (this.mode === 'menu') return '1 a 8';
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
                        this.pixEnabled = !!data.pix; this.cardBrands = data.card_brands || {};
                        this.fiscal = data.fiscal || this.fiscal;
                        this.operator = data.operator || {};
                        if (this.fiscal.pending) this.say(this.fiscal.pending + ' NFC-e pendente(s) de transmissão. Veja em Notas Fiscais.', 'err');
                        if (this.needsRegister) { this.go('open'); this.say('Caixa fechado. Informe o troco inicial para começar.', 'info'); }
                        else if (!this.fiscal.pending) this.say('Caixa livre.', 'ok');
                    } catch (e) { this.say(e.message, 'err'); }
                },

                // ---------- teclado ----------
                onKey(e) {
                    if (this.loading) return;
                    const k = e.key;

                    // Venda enviada sem resposta: pode já estar gravada. Nada muda nela até confirmar.
                    if (this.pendingConfirm && !this.overlay) {
                        if (['Shift', 'Control', 'Alt', 'Meta'].includes(k)) return;
                        e.preventDefault();
                        if (this.busy) return;
                        if (k === 'Enter') { this.finish(); return; }
                        this.beep(false);
                        this.say('A venda foi enviada e a resposta não chegou: ela pode já estar registrada. Aperte Enter para conferir e concluir.', 'err');
                        return;
                    }

                    if (this.overlay) {
                        e.preventDefault();
                        if (this.overlay === 'help') { if (['Escape', 'F1', 'Enter'].includes(k)) this.overlay = null; }
                        else if (this.overlay === 'done') { if (k === 'F7') { this.reprint(); return; } this.overlay = null; if (/^\d$/.test(k)) this.input = k; }
                        else if (this.overlay === 'closed') {
                            if (k === 'F7' || k === 'Enter') { this.printRegister(this.lastClosed); return; }
                            this.overlay = null; this.go('open');
                        }
                        else if (this.overlay === 'pix') {
                            if (k === 'Enter') { const txid = this.pixQr.txid; this.overlay = null; this.pixQr = null; this.commitPayment({ pix_txid: txid }); }
                            else if (k === 'Escape') { this.overlay = null; this.pixQr = null; this.pendingPay = null; this.go('pay'); this.say('Pix cancelado. Falta ' + this.money(this.remaining) + '. Tecle a forma.', 'info'); }
                        }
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
                        if (k === 'Enter') this.authorize('cancel_sale', 'pos.cancel_item', 'cancelar a venda', () => { this.reset(); this.say('Venda cancelada.', 'info'); }, 'confirmCancel');
                        if (k === 'Escape') this.go('sale');
                        return;
                    }
                    if (this.mode === 'menu') {
                        e.preventDefault();
                        const needsOpen = () => { if (!this.register) { this.say('O caixa está fechado.', 'err'); this.go('open'); return true; } return false; };
                        if (k === '1') { if (!needsOpen()) this.go('close'); }
                        if (k === '2' || k === '3') { if (!needsOpen()) { this.movType = k === '2' ? 'sangria' : 'suprimento'; this.go('movAmount'); } }
                        if (k === '4') { if (!needsOpen()) this.go('cancelSale'); }
                        if (k === '5') { this.reprint(); this.go('sale'); }
                        if (k === '6') { this.toggleTheme(); this.go('sale'); }
                        if (k === '7') this.exit();
                        if (k === '8') { if (!needsOpen()) { this.printRegister(this.register); this.go('sale'); } }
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
                        if (this.mode === 'pin') { this._pinThen = null; this.go(this._pinBack); this.say('Autorização cancelada.', 'info'); return; }
                        if (this.mode === 'payAmount') { this.payMethod = null; this.go('pay'); return; }
                        if (this.mode === 'cardBrand' || this.mode === 'cardNsu') { this.pendingPay = null; this.go('pay'); this.say('Cartão cancelado. Tecle a forma.', 'info'); return; }
                        if (this.mode === 'cpf') { this.cpf = null; this.go('sale'); this.say('Continue lançando itens.', 'info'); return; }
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
                            if (this.results[this.active]) { const p = this.results[this.active]; const q = this._qty; this._qty = null; this.go('sale'); this.addLine(p, q); }
                            return;
                        case 'price': return raw ? this.checkPrice(raw) : this.go('sale');
                        case 'cancelItem': return this.cancelItem(raw);
                        case 'discount': return this.applyDiscount(raw);
                        case 'client': return this.pickClient(raw);
                        case 'payAmount': return this.addPayment(raw);
                        case 'cpf': return this.setCpf(raw);
                        case 'cardBrand': {
                            const keys = Object.keys(this.cardBrands);
                            if (raw !== '') {
                                const i = parseInt(raw, 10) - 1;
                                if (!(i >= 0 && i < keys.length)) { this.say('Tecle o número da bandeira (1 a ' + keys.length + ') ou Enter para pular.', 'err'); this.input = ''; return; }
                                this.pendingPay.card_brand = keys[i];
                            }
                            this.go('cardNsu'); return;
                        }
                        case 'cardNsu': {
                            const nsu = raw.replace(/[^A-Za-z0-9-]/g, '').slice(0, 40);
                            return this.commitPayment(nsu ? { nsu } : {});
                        }
                        case 'weight': {
                            if (/^\d{13}$/.test(raw)) { this._weighProduct = null; this.go('sale'); return this.scan(raw); }
                            const kg = this.num(raw);
                            if (!kg || kg <= 0 || kg > 999) { this.say('Peso inválido. Ex.: 0,350 para 350 gramas.', 'err'); this.input = ''; return; }
                            const p = this._weighProduct; this._weighProduct = null; this.go('sale');
                            return this.addLine(p, Math.round(kg * 1000) / 1000);
                        }
                        case 'close': return this.closeRegister(raw);
                        case 'movAmount': {
                            const v = this.num(raw);
                            if (!v || v <= 0) { this.say('Informe um valor.', 'err'); return; }
                            if (this.movType === 'sangria' && this.register?.expected_cash_amount != null && v > this.register.expected_cash_amount + 0.001) { this.say('Sangria maior que o dinheiro na gaveta.', 'err'); this.input = ''; return; }
                            if (this.movType === 'sangria' && !this.canAsk('pos.withdrawal')) { this.noAuthorizer('fazer sangria'); this.go('sale'); return; }
                            this.movAmount = v; this.go('movReason'); return;
                        }
                        case 'movReason': return this.saveMovement(raw);
                        case 'cancelSale': {
                            const n = raw ? parseInt(raw.replace('#', ''), 10) : this.lastSale?.number;
                            if (!n) { this.say('Informe o número da venda (aparece no cupom).', 'err'); return; }
                            this.cancelNumber = n; this.go('cancelSaleReason'); return;
                        }
                        case 'cancelSaleReason': return this.cancelSale(raw);
                        case 'pin': return this.withPin(raw);
                    }
                },

                async scan(raw) {
                    let qty = null; let code = raw;
                    // "3*código" (unidades) ou "0,350*código" (kg)
                    const m = raw.match(/^(\d{1,4}(?:[.,]\d{1,3})?)\s*[*xX]\s*(.*)$/);
                    if (m) { qty = this.num(m[1]); code = m[2].trim(); }
                    if (qty !== null && !(qty > 0)) { this.say('Quantidade inválida.', 'err'); return; }
                    if (this.needsRegister) { this.say('Abra o caixa antes de vender.', 'err'); return; }
                    if (!code) { this._qty = qty; this.go('search'); this.say(qty + ' — busque o produto pelo nome.', 'info'); return; }
                    this.input = '';
                    try {
                        const res = await this.request(this.config.urls.products + '?q=' + encodeURIComponent(code));
                        const exact = res.exact ? res.data[0] : (res.data.length === 1 ? res.data[0] : null);
                        if (exact && exact.scale) { this.addLine(exact, exact.scale.quantity, exact.scale); return; }
                        if (exact) { this._known[code] = exact; this.addLine(exact, qty); return; }
                        if (res.data.length > 1) { this._qty = qty; this.mode = 'search'; this.input = code; this.results = res.data; this.active = 0; this.say('Mais de um produto encontrado: escolha com ↑ ↓ e Enter.', 'info'); return; }
                        this.beep(false); this.say('Produto não encontrado: ' + code, 'err');
                    } catch (e) {
                        // Sem conexão: produto já bipado (nesta página ou já na venda) entra com o preço da última consulta.
                        const known = e.network ? this.knownProduct(code) : null;
                        if (known) {
                            this.addLine(known, qty);
                            this.say('Sem conexão: "' + known.name + '" entrou com o preço da última consulta.', 'info');
                            return;
                        }
                        this.beep(false);
                        this.say(e.network ? 'Sem conexão: não consegui buscar ' + code + '. Bipe de novo em instantes.' : e.message, 'err');
                    }
                },

                addLine(p, qty, scale = null) {
                    if (this.fiscal.active && p.fiscal_ok === false) {
                        this.beep(false);
                        this.say('"' + p.name + '" está sem NCM no cadastro e não pode sair na NFC-e. Peça para cadastrar o NCM do produto.', 'err');
                        return;
                    }
                    const kg = p.unit_type === 'kg';
                    // Produto por peso sem etiqueta e sem peso digitado: pede o peso.
                    if (kg && !scale && qty == null) { this._weighProduct = p; this.go('weight'); this.say('Coloque na balança e digite o peso de "' + p.name + '" (' + this.money(p.price) + '/kg).', 'info'); return; }
                    qty = qty == null ? 1 : qty;
                    if (!kg && !Number.isInteger(qty)) { this.beep(false); this.say('"' + p.name + '" é vendido por unidade: a quantidade tem que ser inteira.', 'err'); return; }
                    const n = ++this.seq;
                    this.lines.push({ n, uuid: p.uuid, name: p.name, barcode: scale ? scale.label : p.barcode, unit_type: p.unit_type, price: p.price, favored_price: p.favored_price, stock: p.stock, quantity: qty, label: scale ? scale.label : null, fixedTotal: scale ? scale.total : null, canceled: false, fresh: true });
                    setTimeout(() => { const l = this.lines.find(x => x.n === n); if (l) l.fresh = false; }, 800);
                    const total = Math.round(this.activeLines.filter(l => l.uuid === p.uuid).reduce((s, l) => s + l.quantity, 0) * 1000) / 1000;
                    if (total > p.stock) this.say('Atenção: o estoque do sistema para "' + p.name + '" é ' + (kg ? p.stock.toLocaleString('pt-BR') + ' kg' : p.stock) + '.', 'err');
                    else if (p.expired_batch) { this.beep(false); this.say('Atenção: há lote vencido de "' + p.name + '" no estoque (venceu em ' + p.expired_batch + '). Confira a validade na embalagem.', 'err'); }
                    else this.say('Item ' + n + ' registrado.', 'ok');
                    if (!p.expired_batch) this.beep(true);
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
                    this.authorize('cancel_item', 'pos.cancel_item', 'cancelar um item', () => {
                        line.canceled = true;
                        if (this.discount > this.subtotal) { this.discount = 0; this.discountPin = null; }
                        this.go('sale');
                        this.say('Item ' + n + ' cancelado: ' + line.name, 'info');
                    }, 'cancelItem');
                },

                applyDiscount(raw) {
                    let value;
                    if (raw.endsWith('%')) { const pct = this.num(raw.slice(0, -1)); value = pct === null ? null : Math.round(this.subtotal * pct) / 100; }
                    else value = raw === '' ? 0 : this.num(raw);
                    if (value === null || value < 0) { this.say('Valor de desconto inválido.', 'err'); return; }
                    const max = this.settings.allow_discount ? Math.round(this.subtotal * (this.settings.max_discount_percent || 0)) / 100 : 0;
                    if (value > max + 0.001) { this.say('Desconto acima do permitido (máximo ' + this.money(max) + ').', 'err'); this.input = ''; return; }
                    const apply = (pin) => {
                        this.discount = value; this.discountPin = value ? pin : null;
                        this.go('sale');
                        this.say(value ? 'Desconto de ' + this.money(value) + ' aplicado.' : 'Desconto removido.', 'info');
                    };
                    // Até o desconto livre sai direto; acima, só com a permissão ou a senha de quem tem.
                    const free = Math.round(this.subtotal * (this.operator.free_discount_percent ?? 100)) / 100;
                    if (value <= free + 0.001) return apply(null);
                    this.authorize('discount', 'pos.discount', 'dar esse desconto', apply, 'discount');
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
                    this.payments = []; this.payMethod = null; this.cpf = null;
                    if (this.fiscal.active) { this.go('cpf'); this.say('Total ' + this.money(this.total) + '. CPF na nota?', 'info'); return; }
                    this.go('pay');
                    this.say('Total ' + this.money(this.total) + '. Tecle a forma de pagamento.', 'info');
                },
                setCpf(raw) {
                    const d = raw.replace(/\D/g, '');
                    if (d && !this.validCpf(d)) { this.beep(false); this.say('CPF inválido. Confira ou Enter vazio para seguir sem CPF.', 'err'); this.input = ''; return; }
                    this.cpf = d || null;
                    this.go('pay');
                    this.say((this.cpf ? 'CPF ' + this.formatCpf(this.cpf) + ' na nota. ' : '') + 'Total ' + this.money(this.total) + '. Tecle a forma de pagamento.', 'info');
                },
                validCpf(c) {
                    if (c.length !== 11 || /^(\d)\1{10}$/.test(c)) return false;
                    for (let t = 9; t < 11; t++) {
                        let sum = 0;
                        for (let i = 0; i < t; i++) sum += Number(c[i]) * (t + 1 - i);
                        if (Number(c[t]) !== ((10 * sum) % 11) % 10) return false;
                    }
                    return true;
                },
                formatCpf(c) { return c.replace(/(\d{3})(\d{3})(\d{3})(\d{2})/, '$1.$2.$3-$4'); },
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
                    this.pendingPay = { method: this.payMethod, amount };
                    this.payMethod = null; this.input = '';
                    if (this.pendingPay.method === 'pix' && this.pixEnabled) { this.go('pay'); return this.showPix(); }
                    if (['credit', 'debit'].includes(this.pendingPay.method) && this.settings.card_ask_details) { this.go('cardBrand'); this.say('Passe o cartão na maquininha. Depois informe a bandeira e o NSU do comprovante.', 'info'); return; }
                    this.commitPayment({});
                },
                commitPayment(extra) {
                    const p = Object.assign({}, this.pendingPay, extra);
                    this.pendingPay = null;
                    if (!p.method) return;
                    this.payments.push(p);
                    if (this.remaining <= 0.001) return this.finish();
                    this.go('pay'); this.say('Falta ' + this.money(this.remaining) + '. Tecle a próxima forma.', 'info');
                },
                async showPix() {
                    this.busy = true; this.say('Gerando o QR do Pix…', 'info');
                    try {
                        const { data } = await this.request(this.config.urls.pix + '?amount=' + this.pendingPay.amount.toFixed(2));
                        this.pixQr = data; this.overlay = 'pix';
                        this.say('Mostre o QR ao cliente. Enter quando o Pix aparecer no banco.', 'info');
                    } catch (err) {
                        this.pendingPay = null; this.go('pay');
                        this.say((err.message || 'Não foi possível gerar o Pix.') + ' Tecle a forma de novo.', 'err');
                    } finally { this.busy = false; }
                },

                async finish(pin = null) {
                    this.busy = true; this.say(this.pendingConfirm ? 'Conferindo a venda…' : 'Registrando a venda…', 'info');
                    // Mesmo identificador em todas as tentativas desta venda: o servidor não grava duas vezes.
                    this.saleUuid = this.saleUuid || this.newUuid();
                    try {
                        const items = {};
                        const labels = [];
                        this.activeLines.forEach(l => {
                            if (l.label) { labels.push({ label: l.label }); return; }
                            items[l.uuid] = Math.round(((items[l.uuid] || 0) + l.quantity) * 1000) / 1000;
                        });
                        const payload = {
                            items: Object.entries(items).map(([product, quantity]) => ({ product, quantity })).concat(labels),
                            payments: this.payments,
                            discount_amount: this.discount || null,
                            client: this.client ? this.client.uuid : null,
                            client_name: !this.client && this.clientName ? this.clientName : null,
                            cpf: this.cpf,
                            manager_pin: pin || this.discountPin || null,
                            sale_uuid: this.saleUuid,
                        };
                        this.pendingConfirm = true;
                        const { data } = await this.request(this.config.urls.sell, { method: 'POST', body: JSON.stringify(payload) });
                        this.register = data.register; this.lastSale = data.order;
                        this.reset();
                        this.overlay = 'done';
                        this.lastSale.fiscal = data.fiscal;
                        if (data.fiscal && data.fiscal.status !== 'authorized') {
                            this.fiscal.pending++;
                            this.say('Venda #' + data.order.number + ' registrada. ' + data.fiscal.message, 'err');
                        } else {
                            this.say('Venda #' + data.order.number + ' registrada.' + (data.fiscal ? ' ' + data.fiscal.message : '') + ' Caixa livre.', 'ok');
                        }
                        if (data.replayed) this.say('A venda #' + data.order.number + ' já tinha sido registrada antes da queda de conexão. Não foi lançada de novo.', 'info');
                        if (this.settings.auto_print_receipt) this.reprint();
                    } catch (e) {
                        this.beep(false);
                        if (e.network) {
                            // Pode ter gravado sem a resposta chegar: segura a venda como está e tenta de novo.
                            this.mode = 'pay';
                            this.say('Sem conexão ao concluir. A venda está guardada; quando a conexão voltar, aperte Enter para concluir.', 'err');
                            return;
                        }
                        // O servidor respondeu com erro: nada foi gravado.
                        this.pendingConfirm = false;
                        if (e.needsPin) { this.busy = false; this.askPin(e.message, (p) => this.finish(p), 'pay'); return; }
                        this.say(e.message, 'err');
                        this.payments = []; this.payMethod = null; this.mode = 'pay'; this.input = '';
                    } finally { this.busy = false; this.focus(); }
                },

                reset() {
                    this.saleUuid = null; this.pendingConfirm = false;
                    this.lines = []; this.seq = 0; this.discount = 0; this.discountPin = null; this.client = null; this.clientName = ''; this.cpf = null;
                    this.payments = []; this.payMethod = null; this.go('sale');
                },
                toggleTheme() {
                    this.theme = this.theme === 'dark' ? 'light' : 'dark';
                    try { localStorage.setItem('comere_pos_theme', this.theme); } catch (e) {}
                    this.say('Tema ' + (this.theme === 'dark' ? 'escuro' : 'claro') + ' ativado.', 'info');
                },
                printRegister(register) {
                    if (!register || !register.report_url) return;
                    window.open(register.report_url + '?print=1', 'caixa', 'width=420,height=820');
                },
                reprint() {
                    if (!this.lastSale) { this.say('Nenhuma venda para reimprimir.', 'err'); return; }
                    window.open(this.lastSale.receipt_url + '?print=1', 'cupom', 'width=420,height=720');
                },

                // ---------- caixa ----------
                async saveMovement(reason, pin = null) {
                    this.busy = true;
                    try {
                        const res = await this.request(this.config.urls.movement, { method: 'POST', body: JSON.stringify({ type: this.movType, amount: this.movAmount, reason: reason || null, manager_pin: pin }) });
                        this.register = res.data.register; this.go('sale');
                        this.say(res.message + ' ' + this.money(this.movAmount) + '.' + (this.register.expected_cash_amount != null ? ' Gaveta: ' + this.money(this.register.expected_cash_amount) + '.' : ''), 'ok');
                    } catch (e) {
                        if (e.needsPin) { this.busy = false; this.askPin(e.message, (p) => this.saveMovement(reason, p), 'sale'); return; }
                        this.say(e.message, 'err'); this.go('movAmount');
                    }
                    finally { this.busy = false; this.focus(); }
                },
                async cancelSale(reason, pin = null) {
                    if (reason.length < 3) { this.say('Informe o motivo do cancelamento.', 'err'); return; }
                    if (!pin && !this.canAsk('pos.cancel_sale')) { this.noAuthorizer('cancelar uma venda'); this.go('sale'); return; }
                    this.busy = true;
                    try {
                        const res = await this.request(this.config.urls.cancel, { method: 'POST', body: JSON.stringify({ number: this.cancelNumber, reason, manager_pin: pin }) });
                        this.register = res.data.register; this.go('sale');
                        this.say(res.message + ' Estoque devolvido. Devolva ' + this.money(res.data.order.total_amount) + ' ao cliente, se ele pagou.', 'ok');
                    } catch (e) {
                        if (e.needsPin) { this.busy = false; this.askPin(e.message, (p) => this.cancelSale(reason, p), 'sale'); return; }
                        this.say(e.message, 'err'); this.go('cancelSale');
                    }
                    finally { this.busy = false; this.focus(); }
                },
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
                // ---------- autorização (RBAC) ----------
                can(permission) { return !this.operator.can || this.operator.can[permission] !== false; },
                // Pode fazer, ou existe alguém com senha que pode autorizar?
                canAsk(permission) { return this.can(permission) || !this.operator.authorizable || this.operator.authorizable[permission] !== false; },
                noAuthorizer(what) {
                    this.beep(false);
                    this.say('Seu perfil não pode ' + what + ' e ninguém com senha na loja pode autorizar. O dono cria a senha em: menu do usuário › Minha senha do caixa.', 'err');
                },
                askPin(why, then, back) {
                    this._pinThen = then; this._pinBack = back || 'sale'; this._pinWhy = why;
                    this.go('pin'); this.say(why, 'info');
                },
                async withPin(raw) {
                    const pin = raw.replace(/\D/g, '');
                    if (!pin) { this.say('Digite a senha (só números).', 'err'); return; }
                    const then = this._pinThen; this._pinThen = null;
                    if (!then) { this.go('sale'); return; }
                    this.go(this._pinBack);
                    await then(pin);
                },
                /** Ação só da tela (cancelar item/venda em andamento, desconto): confere a senha antes de fazer. */
                authorize(action, permission, what, then, back) {
                    if (this.can(permission)) return then(null);
                    if (!this.canAsk(permission)) return this.noAuthorizer(what);
                    const attempt = async (pin) => {
                        this.busy = true;
                        try {
                            const { data } = await this.request(this.config.urls.manager, { method: 'POST', body: JSON.stringify({ action, manager_pin: pin }) });
                            this.busy = false;
                            then(pin);
                            this.say(this.message?.text ? this.message.text + ' Autorizado por ' + data.authorized_by + '.' : 'Autorizado por ' + data.authorized_by + '.', 'info');
                        } catch (e) {
                            this.busy = false; this.beep(false);
                            if (e.needsPin) this.askPin(e.message, attempt, back); else this.say(e.message, 'err');
                        } finally { this.focus(); }
                    };
                    this.askPin('Para ' + what + ', chame quem pode autorizar e peça a senha.', attempt, back);
                },
                exit() {
                    if (!this.config.exitLogout) { window.location.href = this.config.exitUrl; return; }
                    const f = document.createElement('form'); f.method = 'POST'; f.action = this.config.logoutUrl;
                    const t = document.createElement('input'); t.type = 'hidden'; t.name = '_token'; t.value = this.config.csrf;
                    f.appendChild(t); document.body.appendChild(f); f.submit();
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

    <div class="pos" :class="{ light: theme === 'light' }" x-data="posApp(@js($posConfig))" x-cloak>
        <header class="pos-top">
            <div class="pos-logo" x-text="config.companyName.charAt(0).toUpperCase()"></div>
            <div>
                <h1 x-text="config.companyName"></h1>
                <p>Operador: <span x-text="config.operatorName"></span></p>
            </div>
            <div class="pos-spacer"></div>
            <div class="pos-status pay" x-show="fiscal.active && fiscal.environment == 2" title="NFC-e em homologação: notas sem valor fiscal">NFC-e TESTE</div>
            <div class="pos-status closed" x-show="!online" x-cloak title="O caixa não alcança o servidor. A venda em andamento fica guardada.">SEM CONEXÃO</div>
            <div class="pos-status closed" x-show="fiscal.pending > 0" x-text="fiscal.pending + ' NFC-e PENDENTE' + (fiscal.pending > 1 ? 'S' : '')"></div>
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
                            <div class="calc" x-text="qtyText(lastLine) + ' × ' + money(unit(lastLine)) + (isKg(lastLine) ? '/kg' : '') + ' = ' + money(lineTotal(lastLine))"></div>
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
                            <span class="r v" x-text="qtyText(l)"></span>
                            <span class="r v" x-text="money(unit(l))"></span>
                            <span class="r v" style="font-weight:700" x-text="money(lineTotal(l))"></span>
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
                    <div class="sub" x-show="discount > 0"><span>Desconto</span><b style="color:var(--red)" x-text="'− ' + money(discount)"></b></div>
                    <div class="sub" x-show="client || clientName"><span>Cliente</span><b x-text="client ? client.name : clientName"></b></div>
                </div>

                <div class="pos-side">
                    <template x-if="paying && mode !== 'cpf'">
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
                            <div style="font-size:12px;color:var(--muted2)" x-text="(priceInfo.barcode || 'sem código') + ' · estoque ' + priceInfo.stock + (priceInfo.favored_price ? ' · fiado ' + money(priceInfo.favored_price) : '')"></div>
                        </div>
                    </template>

                    <template x-if="mode === 'close' && register">
                        <div>
                            <p class="pos-h">Fechamento do caixa</p>
                            <div class="pos-info"><span>Troco inicial</span><b x-text="money(register.opening_amount)"></b></div>
                            <template x-for="m in (register.blind ? [] : methods)" :key="m.key">
                                <div class="pos-info"><span x-text="m.label"></span><b x-text="money(register.totals_by_payment_method?.[m.key])"></b></div>
                            </template>
                            <div class="pos-info" x-show="register.supplies_amount > 0"><span>Suprimentos</span><b x-text="'+ ' + money(register.supplies_amount)"></b></div>
                            <div class="pos-info" x-show="register.withdrawals_amount > 0"><span>Sangrias</span><b x-text="'− ' + money(register.withdrawals_amount)"></b></div>
                            <div class="pos-info"><span>Vendas</span><b x-text="register.sales_count + (register.cancelled_count ? ' (' + register.cancelled_count + ' cancelada' + (register.cancelled_count > 1 ? 's' : '') + ')' : '')"></b></div>
                            <div class="pos-big due" style="margin-top:10px" x-show="!register.blind"><span>Esperado na gaveta</span><b x-text="money(register.expected_cash_amount)"></b></div>
                            <p style="margin-top:10px;color:var(--muted2)" x-show="register.blind">Conte todo o dinheiro da gaveta e digite o total. A conferência fica com o gerente.</p>
                        </div>
                    </template>

                    <template x-if="!paying && mode !== 'close' && !(mode === 'price' && priceInfo)">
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

        <footer class="pos-cmd" :class="{ pay: paying, warn: ['confirmCancel', 'cancelItem', 'cancelSale', 'cancelSaleReason'].includes(mode) }">
            <div class="pos-results" x-show="results.length && (mode === 'search' || mode === 'client')">
                <template x-for="(r, i) in results" :key="r.uuid">
                    <div :class="{ on: i === active }">
                        <span style="color:var(--dim)" x-text="i + 1"></span>
                        <span x-text="r.name"></span>
                        <span class="meta" x-text="mode === 'client' ? (r.phone || '') : ((r.barcode || 'sem código') + ' · est. ' + r.stock)"></span>
                        <span class="r" style="font-weight:700;color:var(--green2)" x-text="mode === 'client' ? '' : money(r.price)"></span>
                    </div>
                </template>
            </div>
            <div>
                <div class="pos-prompt" x-text="prompt"></div>
                <input x-ref="cmd" class="pos-input" :type="mode === 'pin' ? 'password' : 'text'" autocomplete="off" spellcheck="false"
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
                <template x-if="lastSale && lastSale.fiscal">
                    <p :style="lastSale.fiscal.status === 'authorized' ? 'color:var(--green);font-weight:700' : 'color:var(--amber);font-weight:700'" x-text="lastSale.fiscal.message"></p>
                </template>
                <p>Qualquer tecla para a próxima venda  ·  F7 reimprime o cupom</p>
            </div>
        </div>

        <div class="pos-overlay" x-show="overlay === 'pix'">
            <div class="pos-card pos-pix" x-show="pixQr">
                <p style="margin:0;letter-spacing:.12em;font-weight:700">PAGAR COM PIX</p>
                <div class="huge" x-text="pixQr ? money(pixQr.amount) : ''"></div>
                <div class="pos-pix-qr" x-html="pixQr ? pixQr.svg : ''"></div>
                <p style="margin:4px 0 0" x-text="pixQr ? 'Recebedor: ' + pixQr.receiver : ''"></p>
                <p class="pos-pix-id" x-text="pixQr ? 'Identificador: ' + pixQr.txid : ''"></p>
                <p><b>Enter</b> = Pix recebido (confira no app do banco)  ·  <b>Esc</b> = cancelar</p>
            </div>
        </div>

        <div class="pos-overlay" x-show="overlay === 'closed'">
            <div class="pos-card">
                <h2>Caixa fechado</h2>
                <p x-text="lastClosed ? lastClosed.sales_count + (lastClosed.sales_count === 1 ? ' venda' : ' vendas') + (lastClosed.blind ? '' : ' · ' + money(lastClosed.sales_total)) : ''"></p>
                <div class="huge" x-show="lastClosed && lastClosed.blind" style="font-size:36px" x-text="lastClosed ? 'Contado: ' + money(lastClosed.counted_cash_amount) : ''"></div>
                <p x-show="lastClosed && lastClosed.blind">A conferência fica com o gerente.</p>
                <div class="huge" x-show="lastClosed && !lastClosed.blind" :style="lastClosed && Math.abs(lastClosed.difference_amount) >= 0.01 ? 'color:var(--red);font-size:44px' : 'font-size:44px'"
                     x-text="lastClosed && !lastClosed.blind ? (Math.abs(lastClosed.difference_amount) < 0.01 ? 'Caixa OK' : (lastClosed.difference_amount > 0 ? 'Sobra ' : 'Falta ') + money(Math.abs(lastClosed.difference_amount))) : ''"></div>
                <p><b>Enter</b> ou <b>F7</b> imprime o fechamento  ·  outra tecla continua</p>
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
                    <div class="pos-key"><span class="pos-kbd">F9</span>Menu: fechar caixa, sangria, suprimento, cancelar venda, tema, leitura parcial</div>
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
