<x-filament-panels::page>
    @php($scale = $this->scale())

    {{-- 1. Impressora --}}
    <x-filament::section heading="1. Impressora do cupom"
        description="Imprime um cupom com as bordas do papel, acentos, valores e QR Code. Confira o papel que saiu.">
        <div x-data="{ blocked: false, url: @js($this->printUrl()) }" style="display:flex; flex-direction:column; gap:1rem">
            <div style="display:flex; gap:.75rem; flex-wrap:wrap; align-items:center">
                <x-filament::button icon="heroicon-o-printer"
                    x-on:click="blocked = !window.open(url, 'cupom-teste', 'width=420,height=760')">
                    Imprimir cupom de teste
                </x-filament::button>

                <span style="opacity:.75">Bobina:</span>
                @foreach ([80, 58] as $width)
                    <x-filament::button size="sm" :color="$paper === $width ? 'primary' : 'gray'"
                        :outlined="$paper !== $width" wire:click="setPaper({{ $width }})">
                        {{ $width }} mm
                    </x-filament::button>
                @endforeach
            </div>

            <div x-show="blocked" x-cloak data-test="popup-blocked">
                <x-filament::badge color="danger" icon="heroicon-m-x-circle">O navegador bloqueou a janela do cupom</x-filament::badge>
                <div style="margin-top:.35rem; font-size:.875rem">
                    No caixa isso faz o cupom não sair. Clique no ícone de janela bloqueada no fim da barra de endereço,
                    escolha <b>Sempre permitir pop-ups deste site</b> e teste de novo.
                </div>
            </div>

            <ul style="font-size:.875rem; opacity:.85; list-style:disc; padding-left:1.25rem; display:flex; flex-direction:column; gap:.25rem">
                <li><b>Borda da direita cortada ou faltando:</b> a bobina é mais estreita. Escolha 58 mm e imprima de novo.</li>
                <li><b>Cupom estreito, com sobra dos lados:</b> a bobina é de 80 mm.</li>
                <li><b>Acentos trocados por símbolos:</b> instale o driver da impressora (não use “Texto genérico”).</li>
                <li><b>Margem branca grande ou letra miúda:</b> na janela de impressão, em Mais definições, ponha margens “Nenhuma” e escala 100%.</li>
                <li><b>Sem a janela de confirmação a cada venda:</b> abra o Chrome do caixa pelo atalho com <code>--kiosk-printing</code> no fim do destino.</li>
            </ul>
        </div>
    </x-filament::section>

    {{-- 2. Leitor e 3. Balança: o mesmo campo, como no caixa --}}
    <x-filament::section heading="2. Leitor de código de barras e etiqueta da balança"
        description="Clique no campo e bipe um produto e uma etiqueta da balança. Aparece o que o caixa vai entender.">
        <div x-data="{
                code: '', times: [], result: null, reading: null, noEnter: false, timer: null, history: [],
                key(e) {
                    if (e.key === 'Enter') {
                        e.preventDefault(); clearTimeout(this.timer); this.noEnter = false; this.finish(true); return;
                    }
                    if (e.key.length === 1) {
                        this.times.push(performance.now());
                        clearTimeout(this.timer);
                        this.timer = setTimeout(() => { if (this.code.length >= 4 && this.times.length >= 4 && this.speed() === 'leitor') { this.noEnter = true; this.finish(false); } }, 800);
                    }
                },
                speed() {
                    if (this.times.length < 4) return null;
                    const avg = (this.times[this.times.length - 1] - this.times[0]) / (this.times.length - 1);
                    return avg < 50 ? 'leitor' : 'mao';
                },
                async finish(withEnter) {
                    const code = this.code.trim();
                    this.reading = { code, how: this.speed(), enter: withEnter };
                    this.code = ''; this.times = [];
                    if (!code) return;
                    this.result = await $wire.inspect(code);
                    this.history.unshift({ code, title: this.result.title, status: this.result.status });
                    this.history = this.history.slice(0, 6);
                    this.$refs.input.focus();
                },
                color(s) { return { ok: '#16a34a', warn: '#d97706', error: '#dc2626' }[s]; },
                label(s) { return { ok: 'Certo', warn: 'Atenção', error: 'Erro' }[s]; },
            }" style="display:flex; flex-direction:column; gap:1rem">

            <x-filament::input.wrapper>
                <x-filament::input type="text" x-ref="input" x-model="code" x-on:keydown="key($event)" autofocus
                    autocomplete="off" placeholder="Clique aqui e bipe" style="font-size:1.25rem; letter-spacing:.05em" />
            </x-filament::input.wrapper>

            <template x-if="reading">
                <div style="font-size:.875rem; display:flex; gap:.5rem; flex-wrap:wrap; align-items:center">
                    <span style="opacity:.75">Leitura:</span> <code x-text="reading.code"></code>
                    <span x-show="reading.how === 'leitor'">· veio do leitor</span>
                    <span x-show="reading.how === 'mao'">· parece digitado à mão (para testar o leitor, bipe)</span>
                    <span x-show="reading.enter">· com Enter no fim</span>
                </div>
            </template>

            <div x-show="noEnter" x-cloak data-test="no-enter"
                 style="border-left:4px solid #dc2626; padding:.5rem .75rem; font-size:.875rem">
                <b>O leitor não mandou Enter no fim.</b> O caixa precisa do Enter para lançar o produto.
                No manual do leitor, bipe o código de configuração <b>“Sufixo Enter” (CR ou Carriage Return)</b> e teste de novo.
            </div>

            <template x-if="result">
                <div :style="'border-left:4px solid ' + color(result.status) + '; padding:.5rem .75rem'">
                    <div style="display:flex; gap:.5rem; align-items:center">
                        <span :style="'color:' + color(result.status) + '; font-weight:700'" x-text="label(result.status)"></span>
                        <span style="font-weight:600; font-size:1.05rem" x-text="result.title"></span>
                    </div>
                    <template x-for="line in result.lines">
                        <div style="font-size:.875rem; opacity:.85" x-text="line"></div>
                    </template>
                </div>
            </template>

            <template x-if="history.length > 1">
                <div style="font-size:.8rem; opacity:.7">
                    <div>Últimas leituras:</div>
                    <template x-for="h in history.slice(1)">
                        <div><span :style="'color:' + color(h.status)">●</span> <code x-text="h.code"></code> — <span x-text="h.title"></span></div>
                    </template>
                </div>
            </template>

            <div style="border-top:1px solid rgba(127,127,127,.25); padding-top:.75rem; font-size:.875rem">
                <b>Balança:</b> {{ $scale['summary'] }}
                @if ($scale['example'])
                    <div style="margin-top:.25rem; opacity:.85">
                        Etiqueta de {{ $scale['example']['name'] }} (código {{ $scale['example']['code'] }}) com {{ $scale['example']['value'] }}
                        deveria ser <code>{{ $scale['example']['label'] }}</code>. Pese algo na balança, bipe a etiqueta e compare.
                    </div>
                @elseif ($scale['enabled'])
                    <div style="margin-top:.25rem; opacity:.85">Nenhum produto tem “Código da balança”. Cadastre o mesmo código que está na balança.</div>
                @endif
                <div style="margin-top:.25rem">
                    <x-filament::link :href="\App\Filament\Admin\Pages\RetailModuleSettings::getUrl()" size="sm" icon="heroicon-m-cog-6-tooth">
                        Configurações da balança
                    </x-filament::link>
                </div>
            </div>
        </div>
    </x-filament::section>
</x-filament-panels::page>
