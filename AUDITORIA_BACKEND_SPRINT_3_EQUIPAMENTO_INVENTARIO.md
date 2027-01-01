

# GesKitInfo — Auditoria do Backend | Sprint 3: Equipamento e Inventário

## 1. Objectivo

Realizar uma auditoria técnica e arquitectural ao Backend Laravel do GesKitInfo, com foco no módulo de Equipamento e Inventário.

O objectivo principal do Sprint 3 é disponibilizar um fluxo completo de gestão de equipamentos, incluindo cadastro, listagem, consulta de detalhes, edição e gestão de estados.

O prazo de conclusão é hoje, até às 00h00. Por isso, a auditoria deve ser objectiva, rigorosa e orientada para identificar o caminho mais curto para uma implementação funcional.

## 2. Restrições obrigatórias

Esta tarefa é exclusivamente de leitura.

- Não criar, modificar ou eliminar ficheiros.
- Não executar migrations.
- Não alterar a base de dados.
- Não instalar dependências.
- Não modificar rotas ou configurações.
- Não implementar correcções.
- Não executar operações que alterem dados.

Podes inspeccionar o código, consultar a estrutura da base de dados em modo de leitura e analisar testes existentes.

## 3. Contexto arquitectural

O projecto utiliza:

- Laravel 13.
- PHP 8.4.
- MySQL 8.
- API REST com prefixo `/api/v1`.
- Arquitectura com Form Requests, Controllers, Services, Models e Middleware.
- Laravel Sanctum para autenticação.
- Envelope de resposta padronizado:

`success`, `message`, `data`, `errors`.

O sistema utiliza os perfis SOLICITANTE e TECNICO. A gestão de permissões específicas dos Técnicos está reservada para um Sprint posterior.

Preserva as decisões arquitecturais já implementadas nos módulos anteriores.

## 4. Auditoria das categorias

Verifica se existe implementação de categorias de equipamentos.

Analisa:

- Migration e estrutura da tabela.
- Model e relacionamentos.
- Campos existentes.
- Identificador e nome da categoria.
- Estado activo/inactivo, caso exista.
- Endpoints disponíveis.
- Validação e permissões.
- Relação um-para-muitos entre categoria e equipamentos.

Determina se já existe um endpoint para consultar categorias activas.

## 5. Auditoria dos equipamentos

Verifica a existência e o estado real de implementação de:

- Migration da tabela de equipamentos.
- Model Equipment.
- Relação com EquipmentCategory.
- Campos e tipos de dados.
- Código único do equipamento.
- Estado do equipamento.
- Identificação do utilizador que criou ou actualizou o registo, caso previsto.
- Timestamps.
- Soft deletes ou mecanismo de inactivação.
- Histórico de alterações, se existir.

### Regra obrigatória do código

O código deve seguir a decisão já estabelecida:

`EQP-` + 8 caracteres alfanuméricos aleatórios.

O código deve ser único. Em caso de colisão, deve existir uma nova tentativa.

Não deve ser sequencial nem depender do ID da base de dados.

Verifica se esta regra já está implementada e se é garantida pela base de dados e pela lógica da aplicação.

## 6. Estados do equipamento

Verifica a implementação dos seguintes estados definidos no projecto:

- DISPONIVEL
- EMPRESTADO
- EM_MANUTENCAO
- INDISPONIVEL
- INACTIVO

Analisa:

- Valores armazenados.
- Enum ou constantes utilizadas.
- Estado inicial no cadastro.
- Regras de transição.
- Validação de alterações.
- Separação entre edição dos dados gerais e alteração do estado.

O estado não deve ser alterado através do endpoint normal de edição.

## 7. Auditoria dos endpoints

Verifica a existência e implementação real dos seguintes endpoints:

| Método | Endpoint | Finalidade |
|---|---|---|
| GET | `/api/v1/equipment` | Listagem |
| GET | `/api/v1/equipment/{id}` | Detalhes |
| POST | `/api/v1/equipment` | Cadastro |
| PATCH | `/api/v1/equipment/{id}` | Edição |
| PATCH | `/api/v1/equipment/{id}/status` | Alteração do estado |

Analisa também o endpoint de categorias.

Para cada endpoint, identifica:

- Se existe.
- Controller e método responsável.
- Form Request utilizado.
- Service utilizado.
- Middleware aplicado.
- Permissões exigidas.
- Estrutura do pedido.
- Estrutura da resposta.
- Códigos HTTP.
- Tratamento de erros.

Não assumas que um endpoint está funcional apenas por existir nas rotas.

## 8. Listagem, pesquisa e paginação

Verifica se a listagem suporta:

- `page`
- `per_page`
- `status`
- `category`
- `search`

Avalia a paginação, filtros combinados, pesquisa por nome ou código, ordenação e desempenho das consultas.

Verifica também se os relacionamentos necessários são carregados sem provocar problemas de N+1 queries.

## 9. Cadastro e edição

Analisa as validações necessárias:

- Nome do equipamento.
- Descrição, caso exista.
- Categoria.
- Campos obrigatórios.
- Existência e estado activo da categoria.
- Código gerado exclusivamente pelo Backend.
- Estado inicial.
- Campos protegidos contra alteração.

Na edição PATCH, os campos omitidos devem permanecer inalterados.

O ID, código e estado não devem ser alteráveis pela edição normal.

## 10. Permissões e segurança

Verifica:

- Quem pode consultar equipamentos.
- Quem pode cadastrar.
- Quem pode editar.
- Quem pode alterar estados.
- Se as permissões são aplicadas no Backend, e não apenas na interface Android.
- Se um utilizador inactivo é impedido de realizar operações.
- Se a autenticação e validade da sessão continuam integradas com o Sprint 2.

Não implementar agora o sistema avançado de concessão e revogação de permissões dos Técnicos.

## 11. Fotografias

Verifica se já existe implementação de fotografias dos equipamentos:

- Upload.
- Armazenamento.
- Relação com equipamento.
- Validação de tipo e tamanho.
- Limite máximo de cinco fotografias, conforme as regras do projecto.
- Remoção e consulta.

Identifica o que já existe e o que falta.

Não implementar nada nesta auditoria.

## 12. Testes

Analisa os testes existentes e identifica a cobertura de:

- Categorias.
- Cadastro.
- Código único.
- Listagem.
- Paginação.
- Pesquisa.
- Filtros.
- Consulta de detalhes.
- Edição PATCH.
- Alteração de estado.
- Permissões.
- Equipamentos inactivos.

Distingue testes existentes de testes efectivamente executados.

## 13. Formato do relatório

Apresenta obrigatoriamente:

1. Resumo executivo.
2. Estado actual das categorias.
3. Estado actual dos equipamentos.
4. Estado dos endpoints.
5. Estado das regras de negócio.
6. Estado das permissões.
7. Estado das fotografias.
8. Testes existentes e respectivos resultados.
9. Problemas críticos.
10. Problemas de prioridade média.
11. Funcionalidades já concluídas.
12. Funcionalidades parcialmente implementadas.
13. Funcionalidades ainda por implementar.
14. Plano de implementação ordenado por dependências e prioridade.

Para cada conclusão, apresenta o ficheiro, classe, método ou migration que sustenta a avaliação.

Termina com um veredicto:

- BASE EXISTENTE E REUTILIZÁVEL;
- IMPLEMENTAÇÃO PARCIAL;
- IMPLEMENTAÇÃO PRATICAMENTE DO ZERO.

**Não modifiques absolutamente nada. Quero primeiro conhecer o estado real do Backend para definir a implementação mais eficiente do Sprint 3.**


