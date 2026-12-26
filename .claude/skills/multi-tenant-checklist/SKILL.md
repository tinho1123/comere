---
name: multi-tenant-checklist
description: Use ao criar ou alterar uma migration, Resource/Page do Filament Admin, model ou query que toca dados de uma loja (Company) no Comere — garante isolamento entre tenants e permissões corretas antes de considerar a tarefa pronta.
---

# Checklist de isolamento multi-tenant (Comere)

A regra mais crítica do projeto (ver `CLAUDE.md`): nenhuma query pode vazar dados entre lojas (`Company`). Antes de terminar qualquer tarefa que mexa em dado novo, confira:

## 1. Migration nova
- A tabela tem `company_id` com `->constrained()->onDelete('cascade')`? (exceções: tabelas globais documentadas no `CLAUDE.md`, como `products_categories`, ou tabelas escopadas via relação, como `order_items`.)
- Tem `uuid` único, se o model vai expor rota pública (`getRouteKeyName()`).

## 2. Model novo
- `boot()` seta `company_id` automaticamente a partir do contexto do usuário logado?
- Existe algum scope global ou local para filtrar por `company_id` nas queries, em vez de depender de cada controller lembrar de filtrar manualmente?

## 3. Controller / Service / query nova
- Toda consulta (`Model::query()`, `Model::all()`, relações) está filtrada pela company do usuário autenticado (`auth()->user()->companies->first()->id`) ou pelo tenant corrente do painel Filament?
- Testes cobrem o caso negativo: um usuário da Company A não consegue ler/editar um registro da Company B?

## 4. Resource/Page novo no Admin Panel (`/admin`)
- Usa `use RequiresPermission;` para RBAC de funcionários (ver `docs/MODULO-VAREJO.md` › Funcionários e permissões)?
- Confirma que o Filament já aplica o tenant automaticamente (painel é tenant-aware) e não há bypass manual de `company_id`.

## 5. Antes de finalizar
- Rodar os testes de feature relevantes (`./vendor/bin/phpunit --filter ...`) cobrindo o novo isolamento.
- Se algo aqui não se aplicar (ex.: tabela intencionalmente global), diga explicitamente por quê, em vez de pular a checklist em silêncio.
