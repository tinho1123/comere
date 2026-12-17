# Módulo Varejo (mercadinho / loja de balcão)

Liga por empresa em **Configurações › Módulo Varejo**. Quando ativo, aparece o grupo **Varejo** no menu.

## O que tem

| Parte | Onde | Notas |
|---|---|---|
| Parâmetros do módulo | `companies.retail_enabled` + `companies.retail_settings` (JSON) — `App\Support\RetailSettings` | Toda chave tem padrão em `RetailSettings::DEFAULTS` |
| Código de barras | `products.barcode` (único por empresa) — `App\Rules\Barcode` | GTIN (8/12/13/14 dígitos) valida dígito verificador; outros formatos = código interno |
| Teste do balcão | Varejo › **Teste do balcão** — `CounterTest` (página) + `App\Services\Retail\CounterDiagnosis` | Cupom de teste (`/admin/pdv/{company}/cupom-de-teste`: bordas, acentos, valores, QR) e escolha da bobina 80/58 mm (`receipt_paper_width`, vale para cupom, DANFCE e fechamento). Avisa pop-up bloqueado. Campo de leitura mostra o que o caixa entende de cada bipe: produto, etiqueta da balança com a conta, leitura com erro, leitor sem Enter no fim, e sugere a configuração da balança que acharia o produto |
| Importar produtos | Produtos › **Importar planilha** — `App\Services\Retail\ProductSheetImporter` | .xlsx ou CSV (`;` ou `,`, UTF-8 ou Windows-1252), números BR. Colunas: nome, código de barras, preços, estoque (kg com 3 casas), mínimo, unidade, código da balança, controla validade, categoria (só existentes), NCM/CEST/CFOP/CSOSN-CST/origem. Atualiza pelo código de barras (ou nome); célula vazia não apaga nada. Opção "só conferir" desfaz tudo no fim. Modelo em `/admin/produtos/modelo-importacao.xlsx` |
| Frente de Caixa (PDV) | Varejo › **Frente de Caixa** — `PointOfSale` + `PosController` + `PosSaleService` | Tela cheia, operada só pelo teclado (ver abaixo) |
| Abertura da loja | Varejo › **Abertura da loja** — `OpeningChecklist` (página) + `App\Services\Retail\OpeningChecklist` | O que trava a venda no 1º dia: produtos (sem preço, sem NCM, por quilo sem código da balança, sem estoque), NFC-e (configuração, nota de teste, produção, ligada) e Pix. Cada pendência leva à lista filtrada (filtro "Pendência de cadastro", `App\Support\ProductPendency`). O menu mostra o número de pendências |
| Pagamentos da venda | `order_payments` — `OrderPayment` | Uma venda pode ter várias formas; no dinheiro, o valor já sem o troco |
| Caixa | Varejo › **Caixas** — `CashRegisterSession` + `CashRegisterService` | Abertura com troco, fechamento com contado x esperado |
| Cupom | `GET /admin/pdv/{company}/cupom/{order}` — `resources/views/retail/receipt.blade.php` | 80 mm, **não fiscal** |

## Teclado (sem mouse)

Funciona como os PDVs de supermercado: uma **linha de comando** sempre focada, cujo título diz o que o caixa está pedindo, e uma tecla para cada função. Funciona também com teclado programável de PDV (basta programar as teclas abaixo).

| Tecla | Função |
|---|---|
| `Enter` | Lança o código digitado/bipado |
| `3*código` | Lança 3 unidades (também `3*` e depois bipar) |
| `F2` | Consulta preço sem lançar |
| `F3` | Busca pelo nome (↑ ↓ e Enter) |
| `F4` ou `−` | Cancela item pelo número (Enter = último). O item fica riscado na lista |
| `F5` | Cancela a venda inteira (Enter confirma, Esc volta) |
| `F6` | Desconto na venda (`5`, `5,50` ou `10%`) |
| `F7` | Reimprime o último cupom |
| `F8` | Identifica o cliente (fiado) |
| `F9` | Menu: 1 fechar caixa · 2 sangria · 3 suprimento · 4 cancelar venda finalizada · 5 reimprimir cupom · 6 tema · 7 sair |
| `F10` ou `+` | Pagamento: `1`–`5` escolhe a forma, Enter sem valor = o que falta, `Backspace` tira o último pagamento. Fecha sozinho quando o total é coberto |
| `F1` | Ajuda |

**Tema claro e escuro:** o PDV abre no tema do painel e pode ser trocado em `F9` › `6`. A escolha fica salva no computador do caixa.

Dica: abra o PDV em tela cheia (F11 do navegador, ou atalho do Chrome com `--kiosk`).

## Regras do PDV

- Preço, estoque e desconto sempre conferidos no servidor; a tela só manda produto + quantidade.
- Venda gera `Order` presencial já entregue, com `cash_register_session_id`, `received_amount` e `change_amount`.
- Fiado cria um `FavoredTransaction` por item (com o desconto repartido) — aparece na tela de Fiado.
- Dinheiro esperado no fechamento = troco inicial + dinheiro das vendas (sem troco) + suprimentos − sangrias. Sangria não pode passar do que há na gaveta.
- Cancelar venda finalizada: pelo número da venda, só do caixa aberto do próprio operador, com motivo obrigatório. Devolve o estoque e apaga o fiado (recusa se o cliente já pagou parte).
- Pagamento dividido: só o dinheiro pode passar do total (troco); fiado não combina com outra forma.
- `orders.payment_method` guarda a forma de maior valor; o relatório de vendas por forma de pagamento e o fechamento de caixa usam `order_payments`, então vendas divididas entram certo em cada forma.

## Fora deste módulo (por enquanto)

Produtos por peso/balança (#93), Pix QR dinâmico/TEF (#95), validade/lotes (#97).

# Entrada de mercadoria por XML da NF-e (#96)

**Estoque › Entrada por XML** (para qualquer loja, não só Varejo).

1. **Importar XML da nota**: o arquivo `.xml` que o fornecedor manda (aceita `<nfeProc>` ou `<NFe>`, modelo 55). O fornecedor é achado pelo CNPJ, ou criado. A nota fica como rascunho e o XML é guardado em `storage/app/nfe-entrada/{empresa}/{chave}.xml`.
2. **Conferir**: cada item já vem vinculado quando possível, nesta ordem:
   1. o vínculo usado da última vez com o mesmo fornecedor e o mesmo código (`supplier_product_links`);
   2. o EAN da unidade (`cEANTrib`);
   3. o EAN da embalagem (`cEAN`).
   Unidades por embalagem vêm de `qTrib ÷ qCom`: "2 CX" com "12 UN" tributáveis dá 6 por caixa. Item sem vínculo vira "Criar produto novo", que pede preço de venda (o sistema sugere custo + 30%).
3. **Dar entrada no estoque**: soma as unidades, atualiza o custo (último custo ou custo médio), cria os produtos novos, lembra os vínculos e marca como recebido o pedido ao fornecedor em aberto daquele produto (sem somar o estoque de novo).

O custo de cada unidade inclui produto − desconto + frete, seguro, outras despesas, IPI e ICMS-ST, rateados pela quantidade. A mesma nota (chave de acesso) não entra duas vezes. O XML é lido sem DTD nem acesso à rede.

## NFC-e (nota fiscal do consumidor)

A NFC-e é emitida automaticamente ao finalizar cada venda no PDV, **depois** que a loja preenche a configuração em *Configurações → Nota Fiscal (NFC-e)*. Até lá, o PDV continua imprimindo só o cupom não fiscal.

**O que a loja precisa informar (a emissão só liga com tudo preenchido):**

- CNPJ, inscrição estadual, razão social, endereço e código IBGE da cidade (Cabo Frio: 3300704)
- Regime tributário e tributação padrão (CFOP, CSOSN/CST) — confirmar com o contador
- Certificado digital **A1** (.pfx) e senha — guardados criptografados com a `APP_KEY`
- CSC e ID do CSC (gerados no portal da SEFAZ-RJ, um para homologação e outro para produção)
- Série e próximo número (se já emitiam em outro sistema, continuar a numeração ou usar outra série)

**Virada para produção:** faça uma venda de teste em homologação, troque o ambiente para Produção **e informe o CSC de produção** (o sistema guarda de qual ambiente é o CSC salvo e não liga a NFC-e com o CSC do outro ambiente). Ao trocar o ambiente sem digitar o número, a numeração segue a última nota daquele ambiente e série (em produção, normalmente 1): as notas de teste não deixam buraco. Se a loja vem de outro sistema, digite o próximo número de lá.

**Fluxo no PDV:** F10 → "CPF na nota?" (Enter vazio = sem CPF) → formas de pagamento → nota autorizada e DANFCE impresso com QR Code. Produto sem NCM não entra na venda enquanto a NFC-e estiver ativa.

**Sem internet / SEFAZ fora:** a nota sai em contingência offline (tpEmis 9), o cupom é impresso com o aviso e o comando `fiscal:transmit-pending` (agendado a cada 5 minutos) transmite quando a conexão volta. A SEFAZ exige transmissão em até 24 h; a tela *Notas Fiscais (NFC-e)* alerta as pendentes há mais de 20 h.

**Cancelamento:** cancelar a venda no PDV (F9 → 4) cancela a NFC-e na SEFAZ. No RJ o prazo é de 30 minutos; depois disso o PDV recusa e o cancelamento é feito no portal da SEFAZ.

**Contador:** *Notas Fiscais (NFC-e) → XMLs do mês* baixa um .zip com os XMLs autorizados e os cancelamentos.

**Servidor:** precisa da extensão `soap` do PHP (`apt install php8.4-soap` na VPS) e do agendador (`php artisan schedule:run` no cron a cada minuto).

**Ainda não coberto:** valor aproximado dos tributos por item (tabela IBPT, Lei 12.741), FECP/ICMS-ST para regime normal e IBS/CBS da reforma tributária.

## Entrada pelo código de barras do DANFE

Em **Estoque → Entrada de notas → Ler código de barras da nota**, bipe o código de barras do DANFE (a chave de 44 números). O Comere usa o certificado A1 da loja (o mesmo da NFC-e) para buscar a NF-e completa na SEFAZ (Distribuição DF-e, Ambiente Nacional) e abre a mesma tela de conferência da entrada por XML.

- A SEFAZ só libera o XML completo depois da **Ciência da Operação** (evento 210210), que o Comere registra sozinho. A liberação pode levar alguns minutos: a nota fica "Aguardando SEFAZ" em **Notas a receber** e o agendador (`fiscal:fetch-incoming`, a cada 5 min) tenta de novo e importa para conferência quando chegar. Depois de 48 h sem liberar, a nota fica indisponível e o caminho é o XML.
- **Notas a receber** também lista, de hora em hora, as NF-e emitidas para o CNPJ da loja, mesmo sem o papel. "Importar" registra a ciência e traz a nota.
- As notas de compra são consultadas sempre no ambiente de **produção**, mesmo com a NFC-e em homologação (são notas reais dos fornecedores).
- A SEFAZ bloqueia por 1 h quem consulta demais (cStat 656); o Comere respeita esse intervalo.
- **Enviar XML** continua como alternativa (nota antiga, SEFAZ fora do ar, loja sem certificado).

## Funcionários e permissões (RBAC)

Cada loja monta os próprios perfis. Nenhum perfil vem pronto.

- **Configurações › Perfis de acesso** (`StoreRoleResource`): o nome do perfil e o que ele acessa. São as **ações do caixa** (usar o caixa, cancelar item ou venda em andamento, desconto acima do livre, cancelar venda finalizada, sangria, ver os valores do caixa) e **cada tela do painel**. A lista de telas é lida do próprio painel (`App\Support\Permission::screens()`), então uma tela nova entra sozinha e só o dono a vê até alguém marcá-la num perfil.
- **Gestão › Funcionários** (`UserResource`): o perfil de cada pessoa na loja, ou a marca de **dono**, que acessa tudo. As regras ficam em `App\Services\StoreAccess`: só dono mexe em dono, ninguém muda o próprio acesso e a loja nunca fica sem dono. Quem já usava o sistema antes do RBAC virou dono.
- **Quem altera as permissões:** o dono, ou quem tiver as telas "Perfis de acesso" e "Funcionários" no perfil.
- **Senha do caixa:** cada pessoa cria a sua no menu do usuário › *Minha senha do caixa* (4 a 8 números, com hash em `companies_users.pos_pin`). Quando alguém tenta no caixa uma ação que o perfil não permite, outra pessoa cujo perfil tenha a permissão digita a senha ali mesmo (`ManagerApproval`). São no máximo 5 tentativas erradas por minuto. Fica registrado quem autorizou: `orders.cancel_authorized_by_user_id`, `orders.discount_authorized_by_user_id` e `cash_movements.authorized_by_user_id`.
- **Desconto livre** (Configurações do Varejo): até esse %, qualquer pessoa no caixa dá desconto sem autorização.
- **Fechamento cego:** sem "Ver os valores do caixa", o caixa não mostra o esperado nem a sobra/falta, e o relatório impresso sai com "Conferência com o gerente".
- **Quem só tem o caixa** entra direto na Frente de Caixa, e o "7 Sair" encerra a sessão.

**Para desenvolver:** toda tela nova do painel admin usa o trait `App\Filament\Concerns\RequiresPermission`. Uma regra extra da tela vai em `canAccessScreen()`. O teste `StoreRbacTest::every_panel_screen_is_in_the_catalog_and_checks_its_permission` falha se alguma tela ficar sem. Rota fora do painel que mostra dados da loja confere com `$user->canAccessScreen($company, Tela::class)`.

## Quedas curtas de conexão no caixa

A loja usa internet reserva 4G. Na troca de conexão o caixa fica alguns segundos sem servidor, e o PDV foi preparado para isso:

- **Venda em andamento guardada no navegador** (`localStorage`, por loja e por pessoa): itens, desconto, cliente e pagamentos. Se a página recarregar ou fechar, a venda volta. Venda guardada há mais de 12 horas é descartada.
- **Venda sem duplicar:** cada venda leva um `sale_uuid` gerado pelo caixa, que vira o `uuid` do pedido. Se a resposta da finalização se perder, o caixa trava a venda como está ("Venda enviada — confirmando") e, com Enter, reenvia o mesmo `sale_uuid`. Se a venda já estava gravada, o servidor devolve a mesma venda (`replayed: true`) sem baixar estoque de novo nem emitir outra NFC-e. Se a primeira tentativa caiu antes da nota, ela é emitida nesse momento. Identificador de venda de outra loja é recusado.
- **Indicador "SEM CONEXÃO"** no topo, com tentativa de reconexão a cada 5 s.
- **Bipar sem conexão:** um produto já bipado nesta página, ou que já está na venda, entra com o preço da última consulta. Um produto novo pede para bipar de novo quando a conexão voltar.

Isto **não** é um caixa offline: sem servidor, ele não busca produtos novos nem finaliza a venda, e a NFC-e precisa do servidor.

## Alerta de NFC-e com problema

A nota em contingência (ou na fila) é transmitida sozinha a cada 5 minutos, e a SEFAZ exige a transmissão em até **24 h** da venda. Nota rejeitada significa venda sem documento fiscal válido. `App\Services\Fiscal\FiscalAlerts` avisa a loja assim:

- **Faixa no topo do painel**, em toda tela menos o caixa e o Painel de Pedidos, para quem pode ver Notas Fiscais. Ela diz quantas notas estão paradas e há quanto tempo, quantas foram rejeitadas e o que fazer, e leva até a lista. Fica amarela quando pede atenção e vermelha quando faltam menos de 4 h para o prazo ou o prazo já venceu.
- **Push no celular** (`fiscal:alert`, a cada 15 minutos) em três momentos: nota parada há mais de 1 h ou rejeitada, prazo chegando (20 h) e prazo vencido. Cada aviso sai uma vez, controlado por `fiscal_documents.alert_stage`.
- O push precisa da extensão **GMP ou BCMath** no PHP do servidor. Sem ela, o push não sai, o erro vai para o log e a faixa continua aparecendo.

