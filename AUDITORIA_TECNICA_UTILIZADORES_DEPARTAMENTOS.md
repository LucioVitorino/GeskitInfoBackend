# Auditoria Técnica do Backend GesKitInfo — Utilizadores e Departamentos

**Data da auditoria:** 28/12/2026  
**Âmbito:** infraestrutura REST, persistência, registo, idempotência e serviços de utilizadores/departamentos.  
**Método:** leitura estática do código e configuração; inventário de rotas; consulta da versão da aplicação; testes focados executados após a auditoria inicial. Não foram alterados dados persistentes nem executadas migrations.

## 1. Resumo executivo

O projecto tem uma base Laravel 13 funcional e os fluxos de utilizadores e departamentos estão implementados. Após a auditoria inicial, as correcções API-01, API-02, IDEM-01 e REG-01 foram aplicadas e verificadas com testes focados.

As respostas agora usam o envelope uniforme da API; conflitos de negócio usam HTTP 409; idempotência identifica as violações da constraint-alvo em SQLite e MySQL; e colisões concorrentes de `users.email` são convertidas em `EmailAlreadyRegisteredException`. As alterações mantêm as transacções e não alteraram migrations.

Ainda não há evidência de uma ronda integrada do Sprint nem de execução contra MySQL real. Os contratos técnicos aprovados continuam indisponíveis para comparação e os testes de assinaturas MySQL simulam o formato da excepção, sem ligação a um servidor MySQL.

## 2. Identificação do ambiente e tecnologias

| Item | Evidência observada |
|---|---|
| PHP | CLI 8.4.29 |
| Laravel | 13.49.0 (php artisan --version) |
| Restrição de PHP no Composer | ^8.3, compatível com PHP 8.4 |
| Base de dados | Laravel tem configuração SQLite e MySQL; .env.example escolhe SQLite |
| Testes | PHPUnit 12 configurado para SQLite em memória; só existem testes de exemplo |
| API | Prefixo api/v1 configurado em bootstrap/app.php |
| Repositório Git | Não foi encontrado .git na raiz; histórico e estado Git não puderam ser verificados |
| Documentação contratual | MER, contrato REST, OpenAPI e contrato WebSocket não foram encontrados no projecto nem na pasta Documents pesquisada |

A auditoria não leu valores secretos de .env. O facto de existir uma configuração MySQL no Laravel não comprova que o ambiente actualmente utilizado esteja ligado a MySQL 8.

## 3. Arquitectura e organização actual

O código segue a organização Laravel: Controllers REST em app/Http/Controllers/Api/V1, validação em Form Requests, lógica de registo e gestão em Services, persistência em Models e migrations em database/migrations.

O fluxo de registo está ligado entre RegisterController, RegisterUserRequest, RegisterUserService, IdempotencyService e ApiResponse. A consulta de departamentos é directa no Controller. A gestão de utilizadores delega alterações a UserManagementService, que usa UserAuditService.

Existem também rotas e imports de equipamentos no ficheiro de rotas. Esses componentes não foram avaliados, pois estão fora do âmbito solicitado. A presença deles não foi considerada defeito nesta auditoria.

## 4. Auditoria da infraestrutura da API

### 4.1 Rotas e versionamento

bootstrap/app.php configura routes/api.php com o prefixo api/v1. O inventário observado contém as seguintes rotas dentro do âmbito:

| Método | URL | Resultado implementado |
|---|---|---|
| POST | /api/v1/auth/register | Regista um utilizador solicitante |
| GET | /api/v1/departments | Lista departamentos activos |
| GET | /api/v1/users | Lista, filtra e pagina utilizadores |
| GET | /api/v1/users/{user_id} | Consulta um utilizador |
| PATCH | /api/v1/users/{user_id} | Actualiza perfil próprio ou departamento de outro utilizador |
| PATCH | /api/v1/users/{user_id}/role | Altera papel, com verificação no Service |
| PATCH | /api/v1/users/{user_id}/status | Altera estado, com verificação no Service |
| GET | /api/v1/test | Resposta de estado da API |

O prefixo está implementado e foi confirmado com php artisan route:list --path=api -v.

### 4.2 Respostas, excepções e Request ID

ApiResponse::success() e ApiResponse::error() devolvem success, message, data e errors. Nos erros, errors contém code e details; o Request ID é transportado no cabeçalho X-Request-ID.

**API-01 — Corrigido e verificado**

| Campo | Descrição |
|---|---|
| Ficheiros | app/Support/ApiResponse.php:11-43; bootstrap/app.php:31-153 |
| Componente | Contrato REST |
| Problema original | Sucesso e erro usavam envelopes diferentes. |
| Alteração | ApiResponse::error() agora define success=false e data=null; mantém code e details dentro de errors. O cabeçalho X-Request-ID continua presente. |
| Evidência de validação | ApiResponseEnvelopeTest verifica sucesso, validação, autenticação, autorização, 404, conflitos e erro interno. |
| Estado | Corrigido. A estrutura segue o contrato fornecido pelo utilizador; o documento externo v2.0 não foi localizado para comparação independente. |

O middleware AssignRequestId atribui UUID a cada pedido e define X-Request-ID na resposta (app/Http/Middleware/AssignRequestId.php:12-22). O callback de resposta de excepções também adiciona o cabeçalho para erros API. A atribuição e o cabeçalho estão implementados.

**API-02 — Corrigido e verificado**

| Campo | Descrição |
|---|---|
| Ficheiros | app/Services/Users/UserManagementService.php:237-239, 304-308; bootstrap/app.php:140-153 |
| Componente | Códigos HTTP e tratamento global |
| Problema original | ConflictHttpException era tratada pelo renderer genérico como HTTP 500. |
| Alteração | bootstrap/app.php tem renderer específico para ConflictHttpException: HTTP 409, código BUSINESS_CONFLICT, mensagem genérica e segura, data=null. Não altera a regra do Service. |
| Evidência de validação | ApiResponseEnvelopeTest cobre 409, envelope, código, details nulos e ausência da mensagem interna da excepção. |
| Estado | Corrigido. |

Os handlers mantêm validação (422), não autenticado (401), não autorizado (403), modelo/rota não encontrados (404), e-mail duplicado (409), chave idempotente conflituosa (409), conflito de negócio (409) e erro genérico (500). Os testes focados confirmam que estes status não se confundem.

## 5. Auditoria da persistência e dos modelos

### 5.1 Esquema e relações

- departments: chave primária id, nome único, descrição opcional e estado com valor padrão ACTIVO.
- user_roles: chave primária id, nome único e descrição opcional.
- users: chave primária id, e-mail único, chave estrangeira para departamento e papel, palavra-passe em password_hash, estado e campos auxiliares de autenticação.
- user_audit_logs: chaves estrangeiras para actor e utilizador alvo, com restrictOnDelete e índices por actor/alvo e data.
- Department expõe users(). User expõe department() e role(). UserRole expõe users().

As relações centrais são coerentes com as chaves estrangeiras nas migrations. UserRole declara timestamps = false, compatível com a migration sem colunas de timestamp.

### 5.2 Atributos e segurança de dados

User usa password_hash como coluna de autenticação, aplica cast hashed e oculta esse atributo na serialização. O preenchimento em massa de User está limitado a nome, e-mail e hash; os campos de papel, departamento, estado e privilégio Master são atribuídos explicitamente pelo Service. Isto evita aceitar esses campos administrativos directamente no registo público.

### 5.3 Estados sem restrição de domínio na base de dados

**DB-01 — Estados guardados como texto sem restrição de valores**

| Campo | Descrição |
|---|---|
| Ficheiros | database/migrations/2026_12_28_141839_create_departments_table.php:14-17; database/migrations/2026_12_28_160000_create_users_table.php:25-28 |
| Componente | Integridade da persistência |
| Problema e evidência | departments.status e users.status são strings com valor padrão, sem enum/check constraint visível. A API valida os estados de utilizador nos pedidos de actualização; não há Form Request de escrita de departamentos no âmbito observado. |
| Consequência | Escritas fora desses Form Requests podem persistir valores não previstos. Não foi observada uma escrita inválida em dados reais; trata-se de risco estrutural. |
| Gravidade | Baixa |
| Correcção recomendada | Confirmar os domínios no MER e decidir se a integridade será garantida pela aplicação, por constraint compatível com os ambientes, ou por ambos. Não alterar migrations já aplicadas sem migration adicional. |
| Impede concluir o Sprint? | Não por si só; requer decisão segundo o MER. |

Os índices de unicidade principais (departments.name, user_roles.name, users.email) e as relações por foreign key estão declarados. Não foi feita inspecção da base de dados activa nem das migrations aplicadas.

## 6. Auditoria do registo de utilizadores

O percurso observado é:

1. RegisterUserRequest valida nome, formato de e-mail institucional @isptec.co.ao, departamento existente e activo, e palavra-passe obrigatória.
2. RegisterController exige Idempotency-Key com até 255 caracteres.
3. RegisterUserService normaliza e-mail para minúsculas e remove espaços, verifica duplicação, procura o papel SOLICITANTE e cria a conta em transacção.
4. O papel, estado inicial e flags são definidos pelo Backend; o cliente não escolhe papel nem estado.
5. User aplica cast hashed; a resposta selecciona explicitamente id, nome, e-mail, departamento e papel, sem devolver palavra-passe.
6. EmailAlreadyRegisteredException é mapeada para HTTP 409 com código EMAIL_ALREADY_REGISTERED.

### Resultado do fluxo

O fluxo está **implementado e coerente**, sujeito à disponibilidade dos seeders de departamento e papéis. O Seeder de papéis é idempotente por upsert; o Seeder de departamentos também usa upsert. O DatabaseSeeder chama os seeders de departamentos, papéis e permissões na versão observada; a permissão está fora do aprofundamento desta auditoria.

**REG-01 — Corrigido e verificado**

| Campo | Descrição |
|---|---|
| Ficheiros | app/Services/Auth/RegisterUserService.php:18-21, 44; database/migrations/2026_12_28_160000_create_users_table.php:16 |
| Componente | Registo e unicidade do e-mail |
| Problema original | A verificação prévia não eliminava a corrida entre o SELECT e o INSERT; a violação de users.email podia chegar como QueryException e resultar em HTTP 500. |
| Alteração | RegisterUserService mantém a verificação prévia e trata apenas a violação exacta de users.email durante User::save(). Outras constraints e erros SQL são propagados. A excepção convertida continua a usar o handler 409 existente. |
| Evidência de validação | RegisterUserServiceTest cobre registo normal, e-mail pré-existente, colisão durante save, outra constraint, erro SQL, rollback, HTTP 409 e replay idempotente. |
| Estado | Corrigido. O cenário de colisão SQLite é reproduzido no teste; a assinatura MySQL é simulada, sem servidor MySQL real. |

## 7. Auditoria da idempotência

IdempotencyService calcula HMAC SHA-256 do payload normalizado, cria o registo e executa a operação dentro de DB::transaction. Guarda código HTTP e corpo JSON. A migration declara unicidade composta por actor_scope, endpoint e idempotency_key. Se detecta repetição, compara o hash e reproduz status e corpo; payload diferente lança IdempotencyKeyConflictException.

No Controller de registo, a chave é obrigatória e a identidade é public para o endpoint POST:/api/v1/auth/register. Para este endpoint público, a chave fica isolada por rota e contexto público. Não há outros endpoints mutáveis integrados com o Service no conjunto de rotas de utilizadores observado.

**IDEM-01 — Corrigido e verificado**

| Campo | Descrição |
|---|---|
| Ficheiros | app/Services/Idempotency/IdempotencyService.php:56-67; database/migrations/2026_12_28_154240_create_idempotency_records_table.php:25-28; .env.example (DB_CONNECTION=sqlite); phpunit.xml:25-28 |
| Componente | Repetição idempotente e concorrência |
| Problema original | A detecção dependia do código 1062 e do nome do índice MySQL; o erro SQLite não correspondia a essa assinatura. O catch abrangia também erros da operação principal. |
| Alteração | IdempotencyService captura QueryException apenas durante a reserva e verifica o índice nomeado em MySQL ou as três colunas exactas em SQLite. Erros de outras constraints e da operação principal são repropagados. |
| Evidência de validação | IdempotencyServiceTest cobre replay SQLite, assinatura MySQL simulada, outra constraint em ambos os formatos, erro SQL na operação e rollback. |
| Concorrência | A unique composta e a transacção continuam a serializar a reserva e a operação. O teste simula o resultado MySQL do pedido perdedor após o vencedor confirmar; não executa processos concorrentes reais. |
| Estado | Corrigido no código e validado em SQLite; MySQL real não foi testado. |

**IDEM-02 — Registos sem expiração ou limpeza observável**

| Campo | Descrição |
|---|---|
| Ficheiros | database/migrations/2026_12_28_154240_create_idempotency_records_table.php:14-23; app/Services/Idempotency/IdempotencyService.php |
| Componente | Retenção de idempotência |
| Problema e evidência | A tabela tem timestamps mas não há campo de expiração, comando de limpeza ou política de retenção encontrada. |
| Consequência | A tabela pode crescer sem limite e a mesma chave permanece reservada indefinidamente. A duração contratual não está disponível, portanto não se pode dizer que viole o contrato. |
| Gravidade | Baixa |
| Correcção recomendada | Confirmar a política no contrato aprovado e implementar expiração/limpeza apenas se prevista. |
| Impede concluir o Sprint? | Não, salvo se o contrato definir uma janela de retenção. |

O service guarda apenas status e corpo JSON, não cabeçalhos da resposta original. Isso pode ser suficiente para o endpoint actual, cuja resposta de sucesso não define cabeçalhos funcionais adicionais; deve ser comparado ao contrato. O replay após duplicado é exercitado em SQLite e o resultado de colisão MySQL é simulado, mas a concorrência entre processos não foi executada.

## 8. Auditoria dos serviços de utilizadores e departamentos

### 8.1 Departamentos

DepartmentController::index devolve apenas departamentos ACTIVO, ordenados por nome, com id e name. O payload é pequeno e não tem paginação. O Service de registo valida departamento existente e activo; o Service de actualização de departamento também consulta departamento activo. Não há operações de criação/actualização de departamentos nas rotas observadas, coerente com o âmbito limitado a consulta.

### 8.2 Utilizadores

UserController::index aceita search, department_id, role, status e per_page; a consulta selecciona campos explícitos, carrega relações e pagina por omissão com 15, máximo 100. show também selecciona campos explícitos.

updateProfile só permite ao utilizador alterar o próprio perfil, normaliza os valores e regista auditoria quando há alterações. updateDepartment impede auto-alteração, valida a permissão específica e departamento activo e audita alterações. updateRole e updateStatus usam transacções, locks e gravação de auditoria; esses fluxos administrativos foram lidos apenas na medida necessária para avaliar os serviços deste Sprint, sem aprofundar o desenho de permissões.

Os endpoints mutáveis consultam $request->user() e lançam 401 se não houver actor. Não há middleware de autenticação declarado nas rotas actuais e a autenticação por token está prevista para Sprint posterior. Isto é registado como **dependência futura de integração**, não como falha do Sprint actual de utilizadores/departamentos, conforme a decisão de âmbito recebida.

O UserAuditService grava os valores antigos/novos na mesma transacção aberta pelo Service de negócio. A migration tem referências protegidas por restrictOnDelete e índices de consulta.

## 9. Auditoria dos contratos REST

Não foi encontrado catálogo REST ou contrato Frontend–Backend para verificar nomes finais, campos, códigos, paginação ou envelope. O que pode ser afirmado com base no código:

| Operação | Entrada/consulta implementada | Sucesso observado | Erros observáveis |
|---|---|---|---|
| Registo | JSON validado; cabeçalho obrigatório Idempotency-Key | HTTP 201; envelope comum de sucesso; id, full_name, email, department_id, role | 422 validação; 409 e-mail; 409 idempotência; 500 genérico |
| Departamentos | Sem parâmetros | HTTP 200; lista id, name | Erro genérico se falha interna |
| Lista de utilizadores | Filtros e per_page | HTTP 200; paginator Laravel dentro de data | 422 para filtros inválidos |
| Consulta de utilizador | user_id na URL | HTTP 200; campos seleccionados e relações | 404 se não existir |
| Actualização de utilizador | PATCH; perfil próprio ou departamento isolado | HTTP 200 | 401 sem actor; 403 não autorizado; 404; conflitos de domínio mapeados para 409 |
| Alteração de papel/estado | PATCH com role ou status | HTTP 200 | 401/403/404; conflito do último Master mapeado para 409 |

O formato da paginação é o serializado pelo paginator Laravel. Não foi encontrado Resource/API Resource que fixe um contrato próprio. A compatibilidade desse formato com Android só pode ser confirmada contra a documentação aprovada.

## 10. Compatibilidade com Android

Os endpoints usam métodos HTTP adequados ao tipo geral de operação e URLs versionadas. A validação de entrada e os códigos comuns de sucesso/validação estão presentes. O registo devolve os dados essenciais da conta e não expõe password/hash.

As correcções API-01 e API-02 foram verificadas com testes focados. Permanecem estes limites para confirmar a prontidão completa:

- não há contrato disponível para comparar nomes, paginação ou códigos;
- endpoints de utilizadores dependem da autenticação que ainda será implementada em Sprint posterior;
- não houve execução contra MySQL real nem teste de concorrência entre processos.

Não foram inventados contratos nem inferidos campos para além do código observado.

## 11. Problemas identificados e estado actual

| ID | Gravidade original | Problema | Estado actual |
|---|---|---|---|
| IDEM-01 | Alta | Detecção de duplicado da idempotência dependia apenas da assinatura MySQL | Corrigido; SQLite testado e assinatura MySQL simulada |
| API-02 | Alta | ConflictHttpException caía no handler 500 | Corrigido; renderer 409 testado |
| API-01 | Média | Envelopes de sucesso e erro diferiam | Corrigido conforme a estrutura fornecida; contrato externo indisponível para comparação independente |
| REG-01 | Média | Colisão concorrente de e-mail podia devolver 500 | Corrigido; colisão SQLite reproduzida e MySQL simulado |
| IDEM-02 | Baixa | Sem retenção/limpeza observável dos registos | Por confirmar no contrato; não alterado |
| DB-01 | Baixa | Domínio dos estados não restringido ao nível da base de dados | Por confirmar no MER; não alterado |

### Testes focados executados após a auditoria inicial

| Comando | Resultado |
|---|---|
| php artisan test --filter="ApiResponseEnvelopeTest\|IdempotencyServiceTest" | 14 passaram; 89 asserções |
| php artisan test --filter=RegisterUserServiceTest | 8 passaram; 18 asserções |

Os testes usam SQLite em memória. Os formatos de erro MySQL foram simulados com QueryException; isso não substitui testes de integração com MySQL nem concorrência entre processos.

## 12. Funcionalidades implementadas, parciais e pendentes

| Componente | Classificação | Evidência/limite |
|---|---|---|
| Prefixo versionado e rotas API | Implementado e coerente | api/v1, rotas listadas no Laravel |
| Request ID | Implementado e coerente | Middleware global e cabeçalho de resposta |
| Tratamento global de erros | Implementado e coerente nos cenários testados | Envelope comum; status 401, 403, 404, 409, 422 e 500 cobertos por testes focados |
| Models e relações de utilizador/departamento/papel | Implementado e coerente | Relações correspondem às foreign keys |
| Registo público de solicitante | Implementado e coerente nos testes focados | Verificação prévia e conversão específica da violação de users.email; sem MySQL real |
| Validação institucional/departamento | Implementado e coerente | Domínio ISPTEC e departamento activo |
| Hash e ocultação da palavra-passe | Implementado e coerente | Cast hashed, atributo oculto, resposta explícita |
| Consulta de departamentos | Implementado e coerente | Apenas activos, ordenados por nome |
| Consulta e paginação de utilizadores | Implementado, contrato externo por confirmar | Paginação Laravel e filtros no Controller |
| Actualização do próprio perfil | Implementado e coerente no fluxo observado | Transacção e auditoria de mudanças |
| Alteração de departamento | Parcial no contrato de integração | Service implementado; dependência de autorização e rota/contrato a validar com o Sprint posterior |
| Alteração de papel/estado | Implementado no Service; dependente de auth posterior | Verificação Master no Service; rota sem middleware de token actual |
| Auditoria de alterações de utilizador | Implementado e coerente | Gravação dentro da transacção do Service |
| Idempotência do registo | Implementado e coerente nos testes focados | SQLite exercitado; assinatura de erro MySQL simulada; concorrência real não exercitada |
| Expiração de idempotência | Não implementado/sem evidência | Não existe política ou limpeza encontrada |
| Autenticação por token | Fora do Sprint actual / pendente | Planeada para Sprint posterior |
| Equipamentos, empréstimos, WebSockets | Fora do âmbito desta auditoria | Não avaliados |

## 13. Dependências e bloqueios

1. Disponibilizar MER, catálogo REST e contrato Frontend–Backend aprovados para fechar a comparação contratual.
2. A autenticação por token do Sprint 3 é dependência para integração real dos endpoints de utilizadores; não impede a implementação isolada deste Sprint, mas impede integração autenticada de ponta a ponta.
3. Confirmar um ambiente MySQL 8 isolado para testar as assinaturas reais de violação e concorrência, sem usar a base de dados de desenvolvimento com dados existentes.
4. Confirmar no contrato a retenção de registos idempotentes e, no MER, os domínios válidos de estado.

## 14. Recomendações para concluir o Sprint

1. Comparar envelopes, códigos e paginação com os documentos aprovados quando estiverem disponíveis.
2. Executar os testes integrados do Sprint em base isolada, incluindo os módulos fora do âmbito desta auditoria.
3. Validar assinaturas de unicidade e concorrência em MySQL 8 isolado; os testes actuais não usam um servidor MySQL.
4. Rever as migrations e restrições contra o MER antes de qualquer alteração estrutural; preservar migrations já aplicadas e usar migration adicional se necessário.
5. Não há política de expiração idempotente observável; confirmar se o contrato exige retenção finita.

## 15. Conclusão técnica

| Pergunta | Resposta |
|---|---|
| O fluxo de registo está funcional e coerente? | O caminho normal, a colisão SQLite, o conflito HTTP 409, rollback e replay idempotente passaram nos testes focados. Não foi testada concorrência real entre processos nem MySQL real. |
| A persistência de utilizadores e departamentos está correctamente implementada? | As chaves, relações, unicidades e defaults principais estão presentes e coerentes. Os domínios de estado não têm restrições explícitas de base de dados, risco a confirmar no MER. |
| A idempotência está correctamente implementada? | O replay SQLite, payload divergente, outra constraint e erro SQL foram testados; o formato MySQL foi simulado. A concorrência real em MySQL não foi executada e a expiração não foi encontrada. |
| Os endpoints estão preparados para integração Android? | O envelope e os códigos abordados foram corrigidos e testados. A comparação total ainda depende dos contratos REST/OpenAPI não encontrados. |
| Existem bloqueios técnicos que impeçam concluir o Sprint? | As correcções API-01, API-02, IDEM-01 e REG-01 passaram nos testes focados. A conclusão global do Sprint ainda depende de testes integrados e validação contra os contratos e MySQL. |
| Quais são as correcções indispensáveis? | Nenhuma das quatro correcções auditadas permanece aberta. Faltam validações integradas e confirmação documental/operacional. |
| O que pode ficar para fases posteriores? | Autenticação por token e protecção das rotas, prevista para Sprint posterior; expiração idempotente se não estiver no contrato; revisão de restrições de estado conforme decisão do MER. |

**Estado das correcções auditadas:** API-01, API-02, IDEM-01 e REG-01 implementadas e verificadas com testes focados. **Estado global do Sprint:** ainda não declarado concluído; a ronda integrada e as validações com contratos aprovados e MySQL real permanecem pendentes.

