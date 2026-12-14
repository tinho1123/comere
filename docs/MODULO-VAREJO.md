# Módulo Varejo (mercadinho / loja de balcão)

Liga por empresa em **Configurações › Módulo Varejo**. Quando ativo, aparece o grupo **Varejo** no menu.

## O que tem

| Parte | Onde | Notas |
|---|---|---|
| Parâmetros do módulo | `companies.retail_enabled` + `companies.retail_settings` (JSON) — `App\Support\RetailSettings` | Toda chave tem padrão em `RetailSettings::DEFAULTS` |
| Código de barras | `products.barcode` (único por empresa) — `App\Rules\Barcode` | GTIN (8/12/13/14 dígitos) valida dígito verificador; outros formatos = código interno |
| Importar produtos | Produtos › **Importar planilha** — `App\Services\Retail\ProductCsvImporter` | CSV com `;` ou `,`, UTF-8 ou Windows-1252, números BR. Atualiza pelo código de barras (ou nome) |
| Frente de Caixa (PDV) | Varejo › **Frente de Caixa** — `PointOfSale` + `PosController` + `PosSaleService` | Tela cheia, leitor USB, atalhos F2/F4/F5–F10/Esc, `3*` para quantidade |
| Caixa | Varejo › **Caixas** — `CashRegisterSession` + `CashRegisterService` | Abertura com troco, fechamento com contado x esperado |
| Cupom | `GET /admin/pdv/{company}/cupom/{order}` — `resources/views/retail/receipt.blade.php` | 80 mm, **não fiscal** |

## Regras do PDV

- Preço, estoque e desconto sempre conferidos no servidor; a tela só manda produto + quantidade.
- Venda gera `Order` presencial já entregue, com `cash_register_session_id`, `received_amount` e `change_amount`.
- Fiado cria um `FavoredTransaction` por item (com o desconto repartido) — aparece na tela de Fiado.
- Dinheiro esperado no fechamento = troco inicial + vendas em dinheiro.

## Fora deste módulo (por enquanto)

NFC-e (#94), produtos por peso/balança (#93), Pix QR dinâmico/TEF (#95), entrada por XML (#96), validade/lotes (#97), sangria/suprimento.
