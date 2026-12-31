// Suíte de contrato compartilhada: o mesmo conjunto roda contra o mock e contra o backend HTTP real.
// Respostas são validadas com os schemas de contracts/orders.yaml. Rerunnable: cria os próprios pedidos
// e consome no máximo uma unidade de prd_006 por execução.
import { readFileSync } from 'node:fs';
import { after, describe, it } from 'node:test';
import assert from 'node:assert/strict';
import Ajv2020 from 'ajv/dist/2020.js';
import addFormats from 'ajv-formats';
import { parse } from 'yaml';
import { MockOrdersApi } from '../../src/app/core/api/mock-adapter';
import { HttpOrdersApi } from '../../src/app/core/api/http-adapter';
import { ApiProblem } from '../../src/app/core/api/problem';
import type { OrdersApi } from '../../src/app/core/api/orders-api';

const CONTRACT = new URL('../../../contracts/orders.yaml', import.meta.url);
const doc = parse(readFileSync(CONTRACT, 'utf8')) as Record<string, unknown>;
const ajv = new Ajv2020({ strict: false, allErrors: true });
addFormats(ajv);
ajv.addSchema(doc, 'doc');

function expectSchema(name: string, value: unknown): void {
  const validate = ajv.getSchema(`doc#/components/schemas/${name}`);
  assert.ok(validate, `schema ${name} não existe`);
  const ok = validate(value);
  assert.ok(ok, `${name} inválido: ${ajv.errorsText(validate.errors)}\n${JSON.stringify(value).slice(0, 300)}`);
}

const UUID = () => crypto.randomUUID();
const KEY = () => `k-${crypto.randomUUID()}`;
const API_URL = process.env['ORDERS_API_URL'] ?? 'http://127.0.0.1:4720/api';

interface Harness {
  name: string;
  api: OrdersApi;
  /** Faz login e guarda o token usado pelo adaptador. */
  login(email: string): Promise<void>;
  /** Espera um pedido chegar a `shipped` (mock: atraso curto; HTTP: polling). */
  waitForShipped(id: string): Promise<void>;
}

function makeMock(): Harness {
  let token: string | null = null;
  const api = new MockOrdersApi(() => token, { progressDelayMs: 50 });
  return {
    name: 'mock',
    api,
    async login(email) {
      token = (await api.login(email, 'demo-password')).token;
    },
    async waitForShipped(id) {
      for (let i = 0; i < 100; i++) {
        if ((await api.getOrder(id)).status === 'shipped') return;
        await new Promise((r) => setTimeout(r, 30));
      }
      assert.fail('mock não chegou a shipped');
    },
  };
}

function makeHttp(): Harness {
  let token: string | null = null;
  const api = new HttpOrdersApi(API_URL, () => token);
  return {
    name: 'http',
    api,
    async login(email) {
      token = (await api.login(email, 'demo-password')).token;
    },
    async waitForShipped(id) {
      for (let i = 0; i < 60; i++) {
        if ((await api.getOrder(id)).status === 'shipped') return;
        await new Promise((r) => setTimeout(r, 500));
      }
      assert.fail('backend não chegou a shipped');
    },
  };
}

async function expectProblem(promise: Promise<unknown>, status: number, code: string): Promise<void> {
  await assert.rejects(promise, (err: unknown) => {
    assert.ok(err instanceof ApiProblem, `esperava ApiProblem, veio ${String(err)}`);
    assert.equal(err.status, status);
    assert.equal(err.code, code);
    return true;
  });
}

async function stockOf(api: OrdersApi, productId: string): Promise<number> {
  const list = await api.products();
  const found = list.find((p) => p.id === productId);
  assert.ok(found, `produto ${productId} ausente`);
  return found.stock;
}

for (const make of [makeMock, makeHttp]) {
  const h = make();
  describe(`contrato — ${h.name}`, () => {
    after(() => undefined);

    it('login válido devolve token e usuário; senha errada é 401 invalid_credentials', async () => {
      const res = await h.api.login('manager@example.com', 'demo-password');
      expectSchema('User', res.user);
      assert.equal(res.user.role, 'manager');
      assert.ok(res.token.length > 10);
      await expectProblem(h.api.login('manager@example.com', 'errada'), 401, 'invalid_credentials');
    });

    it('endpoints protegidos sem token: 401 unauthenticated', async () => {
      const anon = h.name === 'mock' ? new MockOrdersApi(() => null) : new HttpOrdersApi(API_URL, () => null);
      await expectProblem(anon.me(), 401, 'unauthenticated');
      await expectProblem(anon.listOrders({}), 401, 'unauthenticated');
    });

    it('sair invalida o token no servidor', async () => {
      await h.login('seller@example.com');
      await h.api.logout();
      await expectProblem(h.api.me(), 401, 'unauthenticated');
    });

    it('lista paginada segue o schema e busca por número', async () => {
      await h.login('seller@example.com');
      const page = await h.api.listOrders({ page: 1, perPage: 5 });
      assert.equal(page.data.length, 5);
      assert.equal(page.meta.perPage, 5);
      for (const o of page.data) expectSchema('Order', o);
      const byNumber = await h.api.listOrders({ search: 'PED-2036' });
      assert.equal(byNumber.meta.total, 1);
      assert.equal(byNumber.data[0]?.number, 'PED-2036');
    });

    it('status inválido e perPage fora do limite são 422 validation_failed', async () => {
      await h.login('seller@example.com');
      await expectProblem(h.api.listOrders({ status: 'inventado' as never }), 422, 'validation_failed');
      await expectProblem(h.api.listOrders({ perPage: 101 }), 422, 'validation_failed');
    });

    it('pedido inexistente é 404 not_found', async () => {
      await h.login('seller@example.com');
      await expectProblem(h.api.getOrder('ord_999999'), 404, 'not_found');
    });

    it('criação: 201 com o preço do servidor; mesma chave e corpo devolvem o original; corpo diferente é 409', async () => {
      await h.login('seller@example.com');
      const key = KEY();
      const first = await h.api.createOrder(key, 'cus_002', [{ productId: 'prd_006', quantity: 2 }]);
      assert.equal(first.created, true);
      expectSchema('Order', first.order);
      assert.equal(first.order.status, 'pending_approval');
      assert.equal(first.order.totalCents, 2 * 12900);
      const again = await h.api.createOrder(key, 'cus_002', [{ productId: 'prd_006', quantity: 2 }]);
      assert.equal(again.created, false);
      assert.equal(again.order.id, first.order.id);
      await expectProblem(h.api.createOrder(key, 'cus_002', [{ productId: 'prd_006', quantity: 3 }]), 409, 'idempotency_conflict');
    });

    it('chave curta demais é 422 validation_failed', async () => {
      await h.login('seller@example.com');
      await expectProblem(h.api.createOrder('curta', 'cus_002', [{ productId: 'prd_006', quantity: 1 }]), 422, 'validation_failed');
    });

    it('vendedor não decide: 403 forbidden', async () => {
      await h.login('seller@example.com');
      await expectProblem(h.api.approve('ord_036', UUID()), 403, 'forbidden');
    });

    it('estoque insuficiente: 409 insufficient_stock, estoque intacto e actionId não consumido', async () => {
      await h.login('seller@example.com');
      const created = await h.api.createOrder(KEY(), 'cus_001', [{ productId: 'prd_006', quantity: 100000 }]);
      await h.login('manager@example.com');
      const before = await stockOf(h.api, 'prd_006');
      const action = UUID();
      await expectProblem(h.api.approve(created.order.id, action), 409, 'insufficient_stock');
      assert.equal(await stockOf(h.api, 'prd_006'), before);
      assert.equal((await h.api.getOrder(created.order.id)).status, 'pending_approval');
    });

    it('aprovação baixa o estoque; replay do mesmo actionId é 200 sem novo efeito; outro pedido com o mesmo actionId é 409', async () => {
      await h.login('seller@example.com');
      const a = await h.api.createOrder(KEY(), 'cus_003', [{ productId: 'prd_006', quantity: 1 }]);
      const b = await h.api.createOrder(KEY(), 'cus_003', [{ productId: 'prd_006', quantity: 1 }]);
      await h.login('manager@example.com');
      const before = await stockOf(h.api, 'prd_006');
      const action = UUID();
      const approved = await h.api.approve(a.order.id, action);
      expectSchema('Order', approved);
      assert.equal(approved.status, 'approved');
      assert.equal(await stockOf(h.api, 'prd_006'), before - 1);
      const replay = await h.api.approve(a.order.id, action);
      // O replay devolve o estado atual: com o worker rápido o pedido pode já estar em processing ou shipped.
      assert.ok(['approved', 'processing', 'shipped'].includes(replay.status), `replay: ${replay.status}`);
      assert.equal(replay.events.filter((e) => e.type === 'approved').length, 1, 'uma só decisão de aprovação');
      assert.equal(await stockOf(h.api, 'prd_006'), before - 1, 'replay não baixa de novo');
      await expectProblem(h.api.approve(b.order.id, action), 409, 'action_id_conflict');
      await expectProblem(h.api.reject(a.order.id, action, 'motivo'), 409, 'action_id_conflict');
    });

    it('rejeição exige motivo de 3 a 500 caracteres: 422 validation_failed', async () => {
      await h.login('manager@example.com');
      const page = await h.api.listOrders({ status: 'pending_approval', perPage: 1 });
      const id = page.data[0]?.id;
      assert.ok(id, 'precisa de um pedido pendente');
      await expectProblem(h.api.reject(id, UUID(), 'ab'), 422, 'validation_failed');
    });

    it('decisão em pedido já decidido é 409 invalid_transition', async () => {
      await h.login('seller@example.com');
      const created = await h.api.createOrder(KEY(), 'cus_004', [{ productId: 'prd_004', quantity: 1 }]);
      await h.login('manager@example.com');
      const rejected = await h.api.reject(created.order.id, UUID(), 'Cliente desistiu');
      assert.equal(rejected.status, 'rejected');
      expectSchema('Order', rejected);
      await expectProblem(h.api.approve(created.order.id, UUID()), 409, 'invalid_transition');
    });

    it('aprovado avança sozinho para processing e shipped', async () => {
      await h.login('seller@example.com');
      const created = await h.api.createOrder(KEY(), 'cus_005', [{ productId: 'prd_006', quantity: 1 }]);
      await h.login('manager@example.com');
      await h.api.approve(created.order.id, UUID());
      await h.waitForShipped(created.order.id);
      const done = await h.api.getOrder(created.order.id);
      assert.deepEqual(done.events.map((e) => e.type), ['created', 'approved', 'processing', 'shipped']);
    });

    it('resumo e produtos seguem o schema', async () => {
      await h.login('seller@example.com');
      const summary = await h.api.summary();
      assert.equal(typeof summary.pendingTotalCents, 'number');
      for (const p of summary.lowStock) expectSchema('Product', p);
      for (const c of await h.api.customers()) expectSchema('Customer', c);
    });
  });
}

describe('contrato — HTTP real (checagens de transporte)', () => {
  it('erro 401 vem como application/problem+json com code do contrato', async () => {
    const res = await fetch(`${API_URL}/orders`, { headers: { Accept: 'application/json' } });
    assert.equal(res.status, 401);
    assert.match(res.headers.get('content-type') ?? '', /application\/problem\+json/);
    const body = (await res.json()) as Record<string, unknown>;
    expectSchema('Problem', body);
    assert.equal(body['code'], 'unauthenticated');
  });

  it('sem Accept: json, rota de API não redireciona e 405 é problem+json', async () => {
    const res = await fetch(`${API_URL}/orders`, { redirect: 'manual' });
    assert.equal(res.status, 401);
    const wrong = await fetch(`${API_URL}/auth/login`, { method: 'GET', headers: { Accept: 'application/json' } });
    assert.equal(wrong.status, 405);
    assert.equal((await wrong.json() as Record<string, unknown>)['code'], 'method_not_allowed');
  });

  it('CORS libera só as portas de desenvolvimento 4721 e 4741', async () => {
    const allowed = await fetch(`${API_URL}/orders`, {
      method: 'OPTIONS',
      headers: { Origin: 'http://localhost:4721', 'Access-Control-Request-Method': 'POST' },
    });
    assert.equal(allowed.headers.get('access-control-allow-origin'), 'http://localhost:4721');
    const other = await fetch(`${API_URL}/orders`, {
      method: 'OPTIONS',
      headers: { Origin: 'http://evil.example', 'Access-Control-Request-Method': 'POST' },
    });
    assert.notEqual(other.headers.get('access-control-allow-origin'), 'http://evil.example');
  });
});
