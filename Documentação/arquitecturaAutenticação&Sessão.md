# DA-01 — Arquitectura de Autenticação e Gestão de Sessões
**Projecto:** GesKitInfo  
**Módulo:** Sprint 2 — Autenticação e Gestão de Sessões  
**Versão:** 1.0  
**Estado:** Decisão aprovada

## 1. Contexto

O GesKitInfo necessita de um mecanismo de autenticação para a aplicação Android, permitindo identificar os utilizadores, proteger os endpoints da API e gerir sessões em diferentes instalações da aplicação.

A solução deve respeitar os seguintes requisitos:

- Access Token com validade de 15 minutos;
- Refresh Token com validade máxima de 30 dias;
- Rotação dos Refresh Tokens;
- Detecção de reutilização de tokens anteriormente consumidos;
- Máximo de duas sessões activas por utilizador;
- Reutilização da sessão quando a autenticação ocorre no mesmo dispositivo;
- Expiração da sessão após 20 minutos de inactividade;
- Revogação independente de cada sessão.

## 2. Decisão arquitectural

Adoptar uma arquitectura híbrida, composta por:

1. **Laravel Sanctum:** emissão, armazenamento, validação e revogação dos Access Tokens.
2. **Implementação própria GesKitInfo:** emissão, armazenamento, validação, rotação e revogação dos Refresh Tokens.
3. **Gestão própria de sessões:** controlo dos dispositivos, actividade, limites e estado das sessões.

Não será adoptado Laravel Passport, uma vez que o projecto não necessita actualmente de implementar um servidor OAuth2 completo.

## 3. Responsabilidades dos componentes

### 3.1. Laravel Sanctum

Será responsável por:

- Emitir Access Tokens;
- Armazenar os tokens através do mecanismo de Personal Access Tokens;
- Validar tokens apresentados através de Bearer Authentication;
- Aplicar a validade individual de 15 minutos;
- Permitir a revogação dos Access Tokens.

Cada Access Token deverá estar associado ao utilizador e à sessão móvel correspondente.

### 3.2. Gestão própria de Refresh Tokens

Será responsável por:

- Gerar tokens aleatórios e criptograficamente seguros;
- Armazenar apenas hashes dos tokens;
- Validar os Refresh Tokens apresentados;
- Emitir um novo Refresh Token após cada renovação bem-sucedida;
- Invalidar o token anterior;
- Registar a relação entre tokens sucessivos;
- Detectar tentativas de reutilização de tokens consumidos;
- Controlar a validade máxima de 30 dias.

### 3.3. Gestão própria de sessões

Será responsável por:

- Associar cada sessão a um utilizador e a um identificador de instalação;
- Controlar o estado da sessão;
- Registar a última actividade;
- Aplicar o limite de duas sessões activas;
- Reutilizar sessões da mesma instalação;
- Aplicar a expiração após 20 minutos de inactividade;
- Coordenar a revogação dos tokens associados.

## 4. Modelo de relacionamento

A arquitectura deverá respeitar a seguinte organização:

- Um utilizador pode possuir várias sessões ao longo do tempo.
- Cada sessão pertence a um único utilizador.
- Cada sessão corresponde a uma instalação da aplicação.
- Cada sessão pode possuir vários Access Tokens ao longo do seu ciclo de vida.
- Cada sessão pode possuir vários registos de Refresh Tokens devido à rotação.
- Cada Refresh Token pertence a uma única sessão.

O modelo deverá reutilizar a entidade `USER_SESSION` já definida no MER, sem criar uma segunda entidade para representar a mesma responsabilidade.

## 5. Parâmetros temporais

| Elemento | Validade |
|---|---:|
| Access Token | 15 minutos |
| Refresh Token | Até 30 dias |
| Inactividade da sessão | 20 minutos |
| Máximo de sessões activas | 2 por utilizador |

A expiração por inactividade será independente da validade do Refresh Token. Um Refresh Token ainda dentro dos 30 dias não poderá renovar uma sessão que já tenha expirado ou sido revogada.

## 6. Regras de segurança

- Nunca armazenar Access Tokens ou Refresh Tokens em texto simples na base de dados.
- Os Refresh Tokens devem ser armazenados através de hashes seguros.
- A rotação deve ser atómica.
- A reutilização de um Refresh Token consumido deve ser detectada.
- A criação de sessões deve respeitar o limite máximo mesmo perante pedidos concorrentes.
- A validade da sessão deve ser verificada pelo Backend.
- O identificador da instalação Android não será considerado uma credencial de autenticação.
- Os tokens não devem ser incluídos em logs ou mensagens de erro.

## 7. Consequências da decisão

### Benefícios

- Aproveitamento dos mecanismos nativos do Laravel;
- Menor complexidade do que uma implementação OAuth2 completa;
- Controlo específico das regras de negócio do GesKitInfo;
- Separação entre autenticação, renovação de credenciais e gestão de sessões;
- Possibilidade de evolução independente dos mecanismos de segurança.

### Responsabilidades adicionais

A equipa terá de implementar e testar a rotação, a detecção de reutilização, o controlo concorrente das sessões e a expiração por inactividade, uma vez que Sanctum não fornece estas regras de negócio automaticamente.

## 8. Decisão final

Fica aprovada a utilização de **Laravel Sanctum para Access Tokens, complementado por Refresh Tokens e gestão de sessões próprios do GesKitInfo**.

Esta decisão constitui a arquitectura de referência para a implementação do Sprint 2.