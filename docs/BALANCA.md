# Balança e produtos por peso (#93)

Para hortifruti, frios, açougue e padaria.

## Cadastro

- **Produto → Vendido por:** *Unidade* ou *Quilo (KG)*. Em quilo, o preço é o do kg e o estoque aceita 3 casas (ex.: 8,500 kg).
- **Código na balança (PLU):** o mesmo número programado na balança para o produto. É único por loja. O campo aparece quando a leitura de etiquetas está ligada.
- Nota de compra em KG (entrada por XML/DANFE) cria o produto novo já como "Quilo".

## Configuração (Configurações → Módulo Varejo → Balança)

A etiqueta da balança é um EAN-13: `prefixo + código do produto + valor + dígito verificador`. Configure igual à balança:

| Campo | Padrão | Observação |
|---|---|---|
| Prefixo | `2` | quase sempre 2 |
| Dígitos do código | 4 | 4, 5 ou 6 |
| A etiqueta traz | preço total | ou o peso (em gramas) |

A tela mostra o formato e um exemplo de etiqueta com a configuração escolhida.

## No PDV

- **Bipar a etiqueta:** lança o produto. Se a etiqueta traz o **preço**, o total da linha é o da etiqueta e o peso é calculado (preço ÷ preço do kg, 3 casas). Se traz o **peso**, o total é peso × preço do kg. Cada etiqueta é uma linha.
- **Sem etiqueta:** ao bipar ou buscar (F3) um produto por quilo, o PDV pede o peso (ex.: `0,350`). Também dá para digitar `0,350*código`.
- Produto por unidade só aceita quantidade inteira.
- No fiado com preço de fiado, o total é recalculado pelo preço de fiado.
- O servidor recalcula tudo a partir da etiqueta: o valor mostrado na tela nunca é confiado.

## NFC-e

Item por peso sai com `uCom`/`uTrib` = `KG` e quantidade com 3 casas. Na etiqueta com preço, o valor unitário é calculado com até 10 casas para quantidade × unitário bater com o total da etiqueta (regra da SEFAZ).

## Fase 2 (não incluída)

Leitura direta da balança pela porta serial/USB (Toledo/Filizola) no caixa.
