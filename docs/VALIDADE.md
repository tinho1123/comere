# Validade e lotes (#97)

## Como ligar
- No cadastro do produto, marque **"Controla validade (lotes)"** nos perecíveis (iogurte, frios, carnes, pães...). Produtos sem a marcação seguem como antes.
- **Configurações → Módulo Varejo → Validade:** quantos dias antes de vencer o sistema avisa (padrão: 7).

## De onde vêm os lotes
- **Entrada de nota (XML/DANFE):** na conferência, cada item tem **Lote** e **Validade**. Se o fornecedor manda o grupo `<rastro>` no XML (lote e validade), os campos já vêm preenchidos. Ao confirmar, cada item vira um lote. Nota com lote/validade já marca o produto como "controla validade".
- **Manual:** em *Estoque → Validades → Registrar lote* ou na aba **Lotes e validade** do produto. "Somar ao estoque" desmarcado só informa a validade do que já está na prateleira (não muda o estoque).

## Saída (FEFO)
- Toda venda (PDV e pedidos do marketplace) baixa primeiro do lote que **vence antes**. Cancelar a venda devolve ao mesmo lote.
- O estoque que já existia antes do controle fica como "sem lote" e é usado depois dos lotes: a venda nunca é travada por causa de lote.
- No PDV, se o próximo lote a sair já venceu, o caixa recebe um aviso para conferir a embalagem (não bloqueia).

## Vencidos
- **Dashboard:** quadro "Validade" com o que venceu e o que vence nos próximos dias.
- **Estoque → Validades:** lista por data de validade, com saldo e valor parado. **Registrar perda** baixa o lote e o estoque e registra a perda como "Vencido" (aparece em Perdas e Quebras). Apagar a perda devolve tudo.
- Em *Perdas e Quebras*, produto com validade permite escolher o lote; sem escolher, sai do que vence primeiro.
