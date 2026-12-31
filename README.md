# Orders (Laravel + Angular) - demonstração

> **Código para avaliação.** Pode ser lido e executado localmente, só para avaliar o trabalho do autor. Não é permitido usar em outros projetos, distribuir ou vender. Veja [LICENSE](LICENSE).
>
> _Source available for evaluation only: you may read it and run it locally. See [LICENSE](LICENSE)._

**Demonstração no ar:** https://lucaseduardo.com/demos/orders-laravel/ · **Portfólio:** https://lucaseduardo.com

Sistema de gestão de pedidos com aprovação, estoque e processamento em fila. A mesma API é consumida por um app Flutter, por isso o contrato em `contracts/orders.yaml` é a referência.

> **Demonstração.** Dados fictícios de `contracts/fixtures/orders.json`. A senha `demo-password` existe só para a demonstração.

## Como rodar (API)

Pré-requisitos: Docker com Compose. PHP e Composer não precisam estar instalados no host.

```bash
cd orders-laravel
export UID_HOST=$(id -u) GID_HOST=$(id -g)   # arquivos gerados pertencem ao seu usuário
docker compose up -d mysql redis
docker compose up init          # gera APP_KEY em volume, migra e semeia (pode rodar de novo)
docker compose up -d api worker relay
```

- API: `http://127.0.0.1:4720/api` (health: `/up`)
- MySQL: `127.0.0.1:4722` (banco `orders`; `orders_test` para testes)
- Redis: sem porta no host, acessível só pelos contêineres do projeto
- Serviços: `mysql`, `redis`, `init` (migra e semeia, depois sai), `api`, `worker` (consome a fila), `relay` (publica o que ficou pendente), `web` (interface estática)
- Encerrar sem apagar dados: `docker compose down`. Apagar tudo (banco, Redis, estoque): `docker compose down -v`

### Testes e qualidade

```bash
# Pest no MySQL de testes (banco orders_test) e no Redis DB 1 com prefixo orders_test_ (o DB 0 é o da demonstração)
docker compose up -d mysql redis
docker compose run --rm --no-deps -e DB_DATABASE=orders_test -e HOME=/tmp api vendor/bin/pest
docker compose run --rm --no-deps -e HOME=/tmp api vendor/bin/pint --test
docker compose run --rm --no-deps -e HOME=/tmp api vendor/bin/phpstan analyse --memory-limit=1G
```

## Decisões principais

- **Ordem de erros:** 401 (middleware) → 403 (papel) → 404 (pedido) → 422 (corpo) → 409 (regra de negócio).
- **actionId:** `UNIQUE` em `order_decisions.action_id`. Dentro da transação, o pedido é travado e o actionId é relido. Mesmo pedido e mesma ação → 200 sem efeito; outro pedido ou outra ação → 409 `action_id_conflict`. Falha de estoque desfaz a decisão, então o mesmo actionId pode ser reenviado depois.
- **Estoque:** produtos são travados por id em ordem crescente (sem deadlock entre pedidos com itens em ordem oposta); quantidades são somadas por produto. `CHECK (stock >= 0)` no banco.
- **Idempotency-Key na criação:** `UNIQUE(user_id, idempotency_key)` + hash do corpo normalizado. Corrida resolvida pela violação de unicidade e releitura.
- **Login:** cinco falhas por e-mail e 20 por IP em um minuto bloqueiam novas tentativas. O token vale 8 horas (`SANCTUM_EXPIRATION_MINUTES`) e "Sair" o apaga no servidor. Atrás de um proxy, configure os proxies confiáveis do Laravel; sem isso, todos dividem o mesmo limite.
- **Números de pedido:** contador em tabela, incrementado com trava de linha.
- **Processamento:** a fila é o Redis (`QUEUE_CONNECTION=redis`). Para que decisão e job valham juntos sem o MySQL fazer o papel de fila, existe uma outbox: `ProcessOrderJob` (approved → processing) é gravado na tabela `outbox` dentro da transação da aprovação. Depois do commit, a própria requisição publica no Redis. Se o Redis estiver fora, a aprovação responde 200 normalmente, a linha fica pendente e o comando `outbox:relay` (serviço `relay`) publica quando o Redis voltar. `ShipOrderJob` (processing → shipped) também passa pela outbox, com atraso configurável (`ORDERS_SHIP_DELAY_SECONDS`, padrão 5); o atraso restante é recalculado na publicação. Entrega é pelo menos uma vez; os dois jobs verificam o estado antes de agir, então repetir não tem efeito extra.
- **Publicação:** cada linha é travada pela chave primária com `FOR UPDATE SKIP LOCKED`, então dois publicadores não mandam o mesmo job (salvo a janela entre o push e a marcação, em que a repetição é inofensiva). A linha só vira `published_at` depois que o Redis aceitou o job. Linhas publicadas são apagadas após 24 h (`ORDERS_OUTBOX_RETENTION_HOURS`).
- **Fila no Redis:** `worker` usa BRPOP curto (`REDIS_QUEUE_BLOCK_FOR`, 2 s) e `retry_after` (90 s) maior que o timeout do job (30 s). Timeouts curtos (`REDIS_TIMEOUT` 1 s de conexão, `REDIS_READ_TIMEOUT` 1 s na API e no relay) para a requisição não ficar presa. O Redis roda com AOF (`appendfsync always`) e `maxmemory-policy noeviction`, para jobs não serem descartados.
- **Seed:** só roda com o banco vazio. Pedidos já `approved`/`processing` da fixture não ganham jobs (ficam estáticos).
- **Erros:** todo erro em `/api/*` sai como `application/problem+json`, com mensagem fixa, sem stack trace.
- **Login:** só tentativas falhas contam, por e-mail + IP (5 por minuto).
- **CORS:** somente `localhost`/`127.0.0.1` nas portas 4721 e 4741.

## Códigos de problema

`invalid_transition` e `insufficient_stock` vêm do contrato. Os demais são escolhas deste projeto (o contrato não os enumera): `invalid_credentials`, `unauthenticated`, `forbidden`, `not_found`, `method_not_allowed`, `validation_failed`, `action_id_conflict`, `idempotency_conflict`, `rate_limited`, `internal_error`.

## Testes da API

46 testes Pest no MySQL e no Redis de teste, incluindo concorrência real com servidor HTTP em paralelo:
- último item de estoque: duas aprovações simultâneas, uma 200 e uma 409, estoque final 0;
- produtos em ordem oposta, 10 pedidos em paralelo, sem deadlock;
- mesmo actionId em 6 requisições paralelas: uma decisão, estoque baixado uma vez;
- mesma Idempotency-Key em 5 criações paralelas: um pedido novo.

Fila e outbox (`tests/Feature/AtomicityTest.php`, `tests/Feature/OutboxTest.php`):
- aprovação com falha ao gravar na outbox: nada gravado, nada na fila;
- rollback não publica (nada vai ao Redis antes do commit);
- estoque insuficiente não deixa linha na outbox;
- Redis fora: aprovação 200 em ~2 s, linha pendente; o relay publica depois e o pedido anda até shipped;
- entrega duplicada (linha republicada): um processamento, um envio;
- envio agendado: o job fica no conjunto de agendados do Redis com o atraso configurado;
- limpeza apaga só linhas publicadas além da retenção.

Sem a trava de produto, o teste do último item falha (verificado).

## Interface (web/)

Angular 22 (standalone, signals, control flow novo), hash routing, base `/demos/orders-laravel/`.

- `./build-web.sh` gera `dist-web/` (modo mock, sem backend). Com backend real: `ORDERS_API=http ORDERS_API_BASE=http://127.0.0.1:4720/api ./build-web.sh`.
- Dois adaptadores atrás de `OrdersApi`: `mock` (regras do backend em memória) e `http`.
- Textos em pt, en e es, com tipo que exige todas as chaves; troca em tempo de execução. Erros são traduzidos pelo `code`, nunca pelo texto do servidor.
- Paletas e nomes vêm de `packages/tokens`. Fontes self-hosted: Fraunces e Inter (SIL Open Font License 1.1, pacotes `@fontsource-variable`).
- Contrato: `pnpm run test:contract` roda o mesmo conjunto contra o mock e contra o HTTP real (`ORDERS_API_URL`, padrão `http://127.0.0.1:4720/api`), com validação por `contracts/orders.yaml`.
- E2E: `pnpm exec playwright test` (fluxos, 3 idiomas, 360 px sem rolagem, axe nos dois temas, sem requisição externa). Capturas: `pnpm exec playwright test tests/e2e/screenshots.spec.ts` gera `screenshots/`.

## Fila e Redis: trade-offs

- **Custo:** um serviço a mais (`redis`) e um processo a mais (`relay`). Em troca, a retirada de trabalho do MySQL é parcial: a outbox ainda grava uma linha por job no MySQL, e o worker ainda consulta a tabela de cache para o sinal de reinício. O ganho é na captação e no agendamento dos jobs, que saem do MySQL e não dependem de polling de tabela.
- **Entrega pelo menos uma vez:** uma republicação pode gerar job duplicado. Os jobs são idempotentes (checam o estado), então o efeito é único.
- **Redis fora:** a aprovação continua respondendo 200 (medido: ~2 s com o Redis parado ou pausado; o nome `redis` falha em ~1 s no DNS). O pedido só anda quando o relay publica, depois que o Redis volta (medido: ~1 s).
- **Falha de rede no meio:** uma falha entre o push e a marcação deixa a linha pendente e o job pode ir duas vezes. Coberto pela idempotência.

## Limitações conhecidas

- Um único Redis, sem réplica nem Sentinel. Se o volume `redisdata` for apagado, os jobs que estavam na fila se perdem e os pedidos ficam parados em `approved` ou `processing`. Não há varredura que recrie jobs, de propósito, para não mexer nos pedidos da fixture.
- O relay e o worker são uma instância cada. Não há painel de jobs; falhas definitivas vão para `failed_jobs` (MySQL).
- O replay de uma aprovação devolve o estado atual do pedido, que pode já estar `processing` ou `shipped`.

- O mock não limita tentativas de login (o limite é só do backend).
- O mock reinicia os dados ao recarregar a página; a sessão (token) persiste.
- Os testes de contrato consomem uma unidade de `prd_006` por execução; o estoque da fixture é finito. Para zerar o HTTP: `docker compose down -v`.
- Os serviços `web` do compose servem `dist-web/`: rode `./build-web.sh` antes de `docker compose up`.
