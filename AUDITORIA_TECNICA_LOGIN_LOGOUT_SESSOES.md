# GesKitInfo Backend — Auditoria Técnica de Login, Logout e Gestão de Sessões

## 1. Contexto

Estamos a desenvolver o GesKitInfo, um sistema de gestão de empréstimo de equipamentos do ISPTEC.

O Backend utiliza Laravel 13 e MySQL.

A autenticação foi concebida com a seguinte abordagem arquitectural:

- Laravel Sanctum para Access Tokens.
- Refresh Tokens próprios do GesKitInfo.
- Gestão própria de sessões através de uma entidade de sessão.
- Identificação dos dispositivos através de `device_id`.
- Limite máximo de dois dispositivos activos por utilizador.
- Controlo de inactividade.
- Rotação e revogação de tokens.

A implementação do mecanismo de autenticação e gestão de sessões foi desenvolvida no Sprint 2.

Pretendemos agora integrar o Login e Logout com a aplicação Android.

## 2. Objectivo da auditoria

Analisa a implementação actual do Backend e produz um relatório técnico detalhado que explique como funcionam:

1. Login.
2. Criação de sessões.
3. Emissão de Access Tokens.
4. Emissão e gestão de Refresh Tokens.
5. Identificação e controlo de dispositivos.
6. Validade e actividade das sessões.
7. Refresh e rotação de tokens.
8. Logout.
9. Revogação de sessões e tokens.
10. Tratamento de erros de autenticação.

A análise deve reflectir exclusivamente o código actualmente existente, não decisões que ainda não tenham sido implementadas.

## 3. Ficheiros e componentes a inspeccionar

Inspecciona os componentes relevantes, incluindo, mas não se limitando a:

### Rotas e endpoints
- routes/api.php
- Rotas de autenticação.
- Rotas protegidas por middleware.

### Controllers
- AuthController.
- Controllers relacionados com sessões e tokens.

### Services
- Serviços responsáveis por Login.
- Serviços responsáveis por Logout.
- Serviços de Refresh Token.
- Serviços de gestão de sessões.

### Models
- User.
- UserSession.
- PersonalAccessToken.
- Outros modelos relacionados com autenticação.

### Middleware
- auth:sanctum.
- EnsureValidUserSession.
- Middleware de controlo de actividade.
- Outros middlewares relacionados com autenticação.

### Form Requests
- Validação dos dados de Login.
- Validação de Refresh Token.
- Validação de Logout.

### Migrations
- user_sessions.
- personal_access_tokens.
- Tabelas de Refresh Tokens, se existentes.
- Alterações relevantes à tabela users.

### Configuração
- config/auth.php.
- config/sanctum.php.
- Outros ficheiros de configuração relacionados com autenticação.

### Testes
- Testes de Login.
- Testes de Logout.
- Testes de Refresh.
- Testes de sessões.
- Testes de autenticação e autorização.

## 4. Análise detalhada do Login

Explica passo a passo:

1. Como o Backend recebe o pedido POST /api/v1/auth/login.
2. Como valida email, password e device_id.
3. Como verifica o estado da conta.
4. Como controla as tentativas de autenticação falhadas.
5. Como funciona o bloqueio após três tentativas.
6. Como verifica se já existe uma sessão activa para o mesmo device_id.
7. Como aplica o limite de dois dispositivos activos.
8. Como cria ou reutiliza uma sessão.
9. Como gera o Access Token.
10. Como gera o Refresh Token.
11. Como associa os tokens à sessão.
12. Como constrói a resposta devolvida ao Android.

Apresenta também um exemplo da estrutura real da resposta JSON, baseado no código existente.

## 5. Análise da gestão de sessões

Explica:

- Como uma sessão é criada.
- Como é identificada.
- Como é associada ao utilizador.
- Como é associada ao dispositivo.
- Como é determinado o estado activo ou revogado.
- Como funciona a validade temporal.
- Como é controlada a inactividade de 20 minutos.
- Como funciona o limite de dois dispositivos.
- O que acontece quando o utilizador inicia sessão num dispositivo já registado.
- Como são tratadas sessões expiradas.
- Como são invalidadas sessões comprometidas.

Identifica claramente as regras implementadas e as regras que ainda não estão garantidas pelo código.

## 6. Análise do Access Token e Refresh Token

Explica separadamente:

### Access Token
- Como é criado.
- Onde é armazenado.
- Como é validado.
- Como é associado à sessão.
- Como é revogado.
- Como o middleware verifica a sua validade.

### Refresh Token
- Como é gerado.
- Como é armazenado no Backend.
- Se é guardado em formato original ou hash.
- Como é validado.
- Como funciona a rotação.
- Como é detectada a reutilização de tokens antigos.
- Como é tratado um Refresh Token expirado.
- Como é feita a revogação.

Identifica o endpoint real utilizado para renovar os tokens e apresenta o seu contrato, se estiver implementado.

## 7. Análise detalhada do Logout

Esta secção é especialmente importante.

Explica exactamente o que acontece quando o Android executa o endpoint de Logout.

Identifica:

1. Endpoint HTTP e método.
2. Middlewares executados.
3. Como o Backend identifica o utilizador autenticado.
4. Como identifica o Access Token actual.
5. Como identifica a sessão correspondente.
6. Se revoga apenas o token actual ou todos os tokens da sessão.
7. Se invalida o Refresh Token associado.
8. Se altera o estado da sessão.
9. Se preserva as sessões dos outros dispositivos.
10. Qual é a resposta JSON devolvida ao Android.

Apresenta o fluxo completo desde o pedido Android até à conclusão do Logout no Backend.

Identifica também o comportamento perante:
- Token expirado.
- Sessão já revogada.
- Utilizador inactivo.
- Pedido sem autenticação.
- Erro interno do servidor.

Não assumas que o Logout invalida todos os tokens: confirma o comportamento no código.

## 8. Contratos da API

Apresenta uma tabela com os endpoints de autenticação realmente implementados:

| Operação | Método | Endpoint | Autenticação | Finalidade |
|---|---|---|---|---|
| Login | | | | |
| Refresh | | | | |
| Logout | | | | |
| Utilizador autenticado | | | | |

Para cada endpoint apresenta:
- Payload de entrada.
- Cabeçalhos necessários.
- Resposta de sucesso.
- Principais respostas de erro.
- Códigos HTTP.

Não inventes endpoints em falta. Assinala explicitamente os que não existem.

## 9. Integração com a aplicação Android

Com base no código real do Backend, explica o que a aplicação Android precisa de fazer para:

1. Iniciar sessão.
2. Armazenar os tokens.
3. Utilizar o Access Token nos pedidos protegidos.
4. Renovar tokens quando necessário.
5. Actualizar os tokens após a rotação.
6. Terminar sessão.
7. Limpar as credenciais locais.
8. Preservar o device_id.
9. Recuperar operações de revogação pendentes quando estiver offline.

Distingue claramente os requisitos obrigatórios dos mecanismos que ainda precisam de ser desenvolvidos no Android.

## 10. Inconsistências e riscos

Procura especificamente:

- Tokens sem sessão associada.
- Sessões sem controlo de validade.
- Refresh Tokens sem rotação.
- Possibilidade de reutilização de tokens revogados.
- Logout que não invalida os Refresh Tokens.
- Sessões que continuam activas indevidamente.
- Problemas de concorrência na criação de sessões.
- Problemas de consistência entre sessão, Access Token e Refresh Token.
- Diferenças entre o contrato documentado e o código implementado.

Não alteres qualquer código para corrigir os problemas encontrados.

## 11. Formato do relatório

Organiza o resultado nas seguintes secções:

1. Resumo executivo.
2. Arquitectura de autenticação.
3. Fluxo completo de Login.
4. Gestão de sessões.
5. Gestão de Access Tokens.
6. Gestão de Refresh Tokens.
7. Fluxo completo de Logout.
8. Contratos dos endpoints.
9. Responsabilidades da aplicação Android.
10. Problemas e riscos identificados.
11. Funcionalidades ainda não implementadas.
12. Diagrama Mermaid dos fluxos de Login, Refresh e Logout.
13. Parecer técnico final.

Sempre que apresentares uma conclusão técnica, indica o ficheiro e o método responsável, incluindo linhas de código quando possível.

## 12. Restrições obrigatórias

- Auditoria exclusivamente de leitura.
- Não modificar, criar ou eliminar ficheiros.
- Não executar migrations.
- Não alterar dados da base de dados.
- Não executar pedidos HTTP que alterem dados.
- Não instalar dependências.
- Não alterar configurações.
- Não implementar correcções.
- Não assumir funcionalidades com base apenas em nomes de classes ou métodos.

**A prioridade é compreender fielmente o comportamento actual do Backend, não propor uma arquitectura nova.**