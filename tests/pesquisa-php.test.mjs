// Testa o api/pesquisa.php (pesquisa de /pesquisa-mei) contra um Admin falso: o
// que vai para o webhook de leads, o que fica gravado no JSONL e o que
// acontece com o Admin fora do ar.
//
// Sobe três servidores embutidos do PHP: o "Admin", que grava cada lead
// recebido, e dois "sites" com uma cópia de api/pesquisa.php e
// api/leads-config.php (sem o api/config.php local, para nunca falar com o
// Admin real): um aponta para o Admin falso, o outro para uma porta fechada.
// Sem PHP na máquina, é pulado.
//
//   node --test 'tests/*.test.mjs'

import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer, connect } from 'node:net';
import { request } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('..', import.meta.url));
const SKIP = spawnSync('php', ['-v']).status === 0 ? false : 'precisa do PHP na máquina';

let dir, admin, sitePort, offlinePort;
const procs = [];

function freePort() {
  return new Promise((resolve) => {
    const srv = createServer().listen(0, '127.0.0.1', () => {
      const { port } = srv.address();
      srv.close(() => resolve(port));
    });
  });
}

async function waitForPort(port, ms = 5000) {
  const until = Date.now() + ms;
  while (Date.now() < until) {
    const ok = await new Promise((resolve) => {
      const s = connect(port, '127.0.0.1', () => { s.end(); resolve(true); });
      s.on('error', () => resolve(false));
    });
    if (ok) return;
    await new Promise((r) => setTimeout(r, 50));
  }
  throw new Error(`servidor não subiu na porta ${port}`);
}

function php(args, env = {}) {
  const p = spawn('php', args, { stdio: 'ignore', env: { ...process.env, ...env } });
  procs.push(p);
  return p;
}

function makeSite(name) {
  const root = join(dir, name);
  mkdirSync(join(root, 'api'), { recursive: true });
  for (const f of ['pesquisa.php', 'leads-config.php']) {
    copyFileSync(join(ROOT, 'api', f), join(root, 'api', f));
  }
  return root;
}

before(async () => {
  if (SKIP) return;
  dir = mkdtempSync(join(tmpdir(), 'devbatista-pesquisa-'));
  admin = join(dir, 'admin');
  mkdirSync(admin);
  writeFileSync(join(admin, 'router.php'), `<?php
$lead = json_decode((string) file_get_contents('php://input'), true);
$line = json_encode(['auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '', 'lead' => $lead]);
file_put_contents(__DIR__ . '/recebidos.jsonl', $line . "\\n", FILE_APPEND | LOCK_EX);
http_response_code(201);
echo json_encode(['id' => 42, 'created' => true]);
`);

  const site = makeSite('site');
  const offline = makeSite('offline');
  const adminPort = await freePort();
  const closedPort = await freePort(); // ninguém escuta aqui: o Admin "fora do ar"
  sitePort = await freePort();
  offlinePort = await freePort();

  const common = { DEVBATISTA_CRM_ENABLED: '1', DEVBATISTA_CRM_TOKEN: 'token-de-teste', DEVBATISTA_RATE_LIMIT_ENABLED: '0' };
  php(['-S', `127.0.0.1:${adminPort}`, join(admin, 'router.php')]);
  php(['-d', 'log_errors=1', '-d', `error_log=${join(dir, 'php-error.log')}`, '-S', `127.0.0.1:${sitePort}`, '-t', site], {
    ...common,
    DEVBATISTA_CRM_URL: `http://127.0.0.1:${adminPort}/webhooks/site-leads`,
    DEVBATISTA_STORAGE_DIR: join(dir, 'storage'),
  });
  php(['-d', 'log_errors=1', '-d', `error_log=${join(dir, 'php-error.log')}`, '-S', `127.0.0.1:${offlinePort}`, '-t', offline], {
    ...common,
    DEVBATISTA_CRM_URL: `http://127.0.0.1:${closedPort}/webhooks/site-leads`,
    DEVBATISTA_STORAGE_DIR: join(dir, 'storage-offline'),
  });
  await Promise.all([waitForPort(adminPort), waitForPort(sitePort), waitForPort(offlinePort)]);
});

after(() => {
  procs.forEach((p) => p.kill('SIGTERM'));
  if (dir) rmSync(dir, { recursive: true, force: true });
});

function post(body, { port = sitePort, headers = {} } = {}) {
  return new Promise((resolve, reject) => {
    const started = Date.now();
    const req = request({
      host: '127.0.0.1', port, path: '/api/pesquisa.php', method: 'POST',
      headers: { 'Content-Type': 'application/json', 'User-Agent': 'Mozilla/5.0 (teste)', ...headers },
    }, (res) => {
      let raw = '';
      res.on('data', (c) => { raw += c; });
      res.on('end', () => resolve({ status: res.statusCode, body: raw ? JSON.parse(raw) : null, ms: Date.now() - started }));
    });
    req.on('error', reject);
    req.end(typeof body === 'string' ? body : JSON.stringify(body));
  });
}

const jsonl = (file) => (existsSync(file)
  ? readFileSync(file, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l))
  : []);
const month = () => new Date().toISOString().slice(0, 7);
const stored = (storage = 'storage') => jsonl(join(dir, storage, 'leads', `${month()}.jsonl`));
const integrations = (storage = 'storage') => jsonl(join(dir, storage, 'integrations', `${month()}.jsonl`));
const received = () => jsonl(join(admin, 'recebidos.jsonl'));

async function waitFor(fn, ms = 4000) {
  const until = Date.now() + ms;
  while (Date.now() < until) {
    const hit = fn();
    if (hit) return hit;
    await new Promise((r) => setTimeout(r, 50));
  }
  return null;
}

let seq = 0;
const valid = (extra = {}) => ({
  name: `Joana Teste ${++seq}`,
  phone: '+55 (11) 98765-4321',
  business: 'Salão de beleza',
  size: 'so_eu',
  clients_control: 'whatsapp',
  finance_control: 'caderno',
  pain: 'sobra_mes',
  pain_other: '',
  price: '30_60',
  wants_trial: true,
  consent: true,
  website: '',
  tracking: { utm_source: 'whatsapp', utm_campaign: 'pesquisa_mei', utm_content: 'ginga', page: '/pesquisa-mei' },
  meta: { elapsed_ms: 20000, page_url: 'https://www.devbatista.com/pesquisa-mei' },
  ...extra,
});

test('resposta válida: 201, grava no JSONL e manda ao Admin pelo contrato do contato', { skip: SKIP }, async () => {
  const input = valid();
  const res = await post(input, { headers: { Origin: 'https://www.devbatista.com' } });
  assert.equal(res.status, 201);
  const id = res.body.data.lead_id;
  assert.match(id, /^[0-9a-f]{16}$/);

  const record = stored().find((r) => r.id === id);
  assert.ok(record, 'a resposta deveria estar no storage/leads');
  assert.equal(record.source, 'survey_mei');
  assert.equal(record.phone, '11987654321');
  assert.equal(record.wants_trial, true);
  assert.equal('honeypot' in record, false);

  const hit = await waitFor(() => received().find((r) => r.lead.site_id === id));
  assert.ok(hit, 'o Admin deveria receber o lead');
  assert.equal(hit.auth, 'Bearer token-de-teste');
  assert.equal(hit.lead.source, 'contact');
  assert.equal(hit.lead.need, 'nao_sei');
  assert.equal(hit.lead.consent, true);
  assert.equal(hit.lead.company, 'Salão de beleza');
  assert.equal(hit.lead.summary, 'Pesquisa MEI pelo site: Não saber quanto sobrou no mês · pagaria R$ 30 a R$ 60 · quer testar');
  assert.equal(hit.lead.details, [
    'Pesquisa MEI (ferramenta de gestão)',
    `Nome: ${input.name}`,
    'WhatsApp: 11987654321',
    'Ramo: Salão de beleza',
    'Pessoas no negócio: Só eu',
    'Controle de clientes e contatos: No próprio WhatsApp',
    'Controle do financeiro: Caderno ou papel',
    'Maior dor de cabeça: Não saber quanto sobrou no mês',
    'Pagaria por mês: R$ 30 a R$ 60',
    'Quer testar a primeira versão: sim',
    '',
    'utm_source: whatsapp',
    'utm_campaign: pesquisa_mei',
    'utm_content: ginga',
    'page: /pesquisa-mei',
  ].join('\n'));

  const log = await waitFor(() => integrations().find((r) => r.lead_id === id));
  assert.equal(log.results.crm.status, 'ok');
});

test('"Outra" dor vai com o texto; sem querer testar, o resumo não diz que quer', { skip: SKIP }, async () => {
  const res = await post(valid({ pain: 'outro', pain_other: 'Organizar a agenda', wants_trial: false }));
  assert.equal(res.status, 201);
  const hit = await waitFor(() => received().find((r) => r.lead.site_id === res.body.data.lead_id));
  assert.match(hit.lead.details, /Maior dor de cabeça: Outra: Organizar a agenda/);
  assert.match(hit.lead.details, /Quer testar a primeira versão: não/);
  assert.doesNotMatch(hit.lead.summary, /quer testar/);
});

test('honeypot preenchido: 200 e nada é gravado nem enviado', { skip: SKIP }, async () => {
  const name = 'Robô Honeypot';
  const res = await post(valid({ name, website: 'https://spam.example' }));
  assert.equal(res.status, 200);
  await new Promise((r) => setTimeout(r, 300));
  assert.equal(stored().some((r) => r.name === name), false);
  assert.equal(received().some((r) => r.lead.name === name), false);
});

test('respondido rápido demais (menos de 3 s) é tratado como robô', { skip: SKIP }, async () => {
  const name = 'Robô Apressado';
  const res = await post(valid({ name, meta: { elapsed_ms: 900 } }));
  assert.equal(res.status, 200);
  await new Promise((r) => setTimeout(r, 300));
  assert.equal(stored().some((r) => r.name === name), false);
});

test('validação: 422 com o erro de cada campo', { skip: SKIP }, async (t) => {
  const cases = {
    name: { name: 'A' },
    phone: { phone: '9876-5432' },
    business: { business: '' },
    size: { size: 'muitos' },
    clients_control: { clients_control: '' },
    finance_control: { finance_control: 'banco' },
    pain: { pain: 'tudo' },
    pain_other: { pain: 'outro', pain_other: '' },
    price: { price: 'gratis' },
    consent: { consent: false },
  };
  for (const [field, extra] of Object.entries(cases)) {
    await t.test(field, async () => {
      const res = await post(valid(extra));
      assert.equal(res.status, 422);
      assert.deepEqual(Object.keys(res.body.error.fields), [field]);
    });
  }
});

test('Admin fora do ar: o visitante recebe 201 e a resposta fica gravada', { skip: SKIP }, async () => {
  const res = await post(valid(), { port: offlinePort });
  assert.equal(res.status, 201);
  const id = res.body.data.lead_id;
  assert.ok(stored('storage-offline').find((r) => r.id === id));
  const log = await waitFor(() => integrations('storage-offline').find((r) => r.lead_id === id));
  assert.equal(log.results.crm.status, 'error');
});

test('Origin desconhecida: 403', { skip: SKIP }, async () => {
  const res = await post(valid(), { headers: { Origin: 'https://site-estranho.example' } });
  assert.equal(res.status, 403);
});

test('só aceita POST com JSON', { skip: SKIP }, async () => {
  const res = await post('name=x', { headers: { 'Content-Type': 'application/x-www-form-urlencoded' } });
  assert.equal(res.status, 415);
});
