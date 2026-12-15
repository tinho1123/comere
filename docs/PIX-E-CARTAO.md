# Pix e cartão no PDV (#95 — primeira etapa)

## Pix com QR na tela
Em **Configurações → Módulo Varejo → Pix e cartão**, cadastre a **chave Pix da loja**, o **nome do recebedor** e a **cidade**. A chave é conferida (CPF/CNPJ com dígito, celular com DDD, e-mail ou chave aleatória) e guardada normalizada.

No PDV, ao escolher **Pix**, a tela mostra o QR (copia e cola do padrão BR Code do Banco Central) **com o valor exato** e um identificador da venda (`PDV…`). O cliente paga pelo app do banco; o caixa confere o Pix no app da loja e tecla **Enter**. **Esc** cancela e volta para as formas de pagamento.

- Funciona com qualquer banco, sem contrato e sem taxa de intermediador.
- O identificador fica salvo no pagamento e aparece no extrato do banco na maioria dos casos, o que facilita a conferência.
- **Limite:** a confirmação é do caixa (QR estático com valor). A baixa automática exige um PSP (Mercado Pago, Efí, Asaas…) com QR dinâmico e webhook — próxima etapa, quando a loja escolher o banco/PSP.

## Cartão
A maquininha continua separada (POS da Stone, Cielo, Mercado Pago etc.). Com **"Pedir bandeira e NSU"** ligado, depois do valor o PDV pergunta a **bandeira** (1 a 6) e o **NSU/DOC** do comprovante. Os dois podem ser pulados com Enter.

- Bandeira e autorização vão para a NFC-e (`tBand`/`cAut`, com `tpIntegra` = 2).
- **Varejo → Conferência cartão/Pix:** cada recebimento em cartão ou Pix do dia (ou de outro dia), com bandeira, NSU, identificador do Pix e total, para comparar com o extrato da maquininha e do banco. Vendas canceladas não aparecem.

## Próxima etapa (depende da loja)
- **Pix dinâmico com baixa automática:** escolher o PSP e gerar as credenciais.
- **Maquininha integrada (TEF/POS integrado):** depende do adquirente e do modelo da máquina.
