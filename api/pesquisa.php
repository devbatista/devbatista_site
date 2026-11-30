<?php

declare(strict_types=1);

/**
 * DevBatista — pesquisa de MVP da ferramenta de gestão para MEI, pequeno
 * empresário e autônomo (/pesquisa-mei).
 *
 * Mesmo desenho do api/contato.php: aceita só POST com JSON, valida, grava
 * no JSONL dos leads (storage/leads/, com "source": "survey_mei"), responde
 * e só depois manda o lead ao Admin, servidor a servidor, pelo
 * crm_request() com o SITE_LEADS_TOKEN.
 *
 * No Admin a resposta entra pelo mesmo contrato do formulário de contato
 * (source "contact", need "nao_sei"): o resumo diz que é a pesquisa e as
 * respostas vão inteiras nas observações do lead.
 */

// Nunca vazar stack trace para o cliente.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Referrer-Policy: strict-origin-when-cross-origin');

require_once __DIR__ . '/leads-config.php';

// ============================================================
// Limites
// ============================================================
const SURVEY_MAX_BODY_BYTES = 16384;  // 16 KB
const SURVEY_MAX_NAME = 120;
const SURVEY_MAX_BUSINESS = 120;
const SURVEY_MAX_TEXT = 500;
const SURVEY_MAX_TRACKING = 255;
const SURVEY_MIN_ELAPSED_MS = 3000;   // abaixo disso ninguém respondeu 5 perguntas

// ============================================================
// Opções: valor => rótulo. Espelham as opções de pesquisa-mei.html.
// ============================================================
const SURVEY_SIZES = [
    'so_eu' => 'Só eu',
    '2_5' => '2 a 5 pessoas',
    '6_10' => '6 a 10 pessoas',
    '11_mais' => '11 ou mais',
];

const SURVEY_CONTROLS = [
    'caderno' => 'Caderno ou papel',
    'planilha' => 'Planilha',
    'whatsapp' => 'No próprio WhatsApp',
    'sistema' => 'Sistema ou aplicativo',
    'cabeca' => 'De cabeça, não controlo',
];

const SURVEY_PAINS = [
    'perder_cliente' => 'Perder cliente por falta de retorno',
    'sobra_mes' => 'Não saber quanto sobrou no mês',
    'cobranca' => 'Cobrar quem está devendo',
    'presenca' => 'Aparecer no Google e no Instagram',
    'outro' => 'Outra',
];

const SURVEY_PRICES = [
    'ate_30' => 'Até R$ 30',
    '30_60' => 'R$ 30 a R$ 60',
    '60_100' => 'R$ 60 a R$ 100',
    'mais_100' => 'Mais de R$ 100',
];

const SURVEY_TRACKING_FIELDS = [
    'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term',
    'fbclid', 'gclid', 'gbraid', 'wbraid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id',
    'landing_page', 'referrer', 'page',
];

// ============================================================
// Resposta
// ============================================================
function survey_respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function survey_fail(int $status, string $code, string $message, array $fields = []): void
{
    $error = ['code' => $code, 'message' => $message];
    if ($fields !== []) {
        $error['fields'] = $fields;
    }
    survey_respond($status, ['ok' => false, 'error' => $error]);
}

/** Entrega a resposta e segue em segundo plano: o Admin não segura a tela de obrigado. */
function survey_respond_and_continue(int $status, array $payload): void
{
    $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    http_response_code($status);
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;

    ignore_user_abort(true);

    foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $finish) {
        if (function_exists($finish)) {
            $finish();
            return;
        }
    }

    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}

// ============================================================
// Entrada
// ============================================================
function survey_client_ip(): string
{
    $candidates = [$_SERVER['HTTP_CF_CONNECTING_IP'] ?? '', $_SERVER['REMOTE_ADDR'] ?? ''];
    foreach ($candidates as $ip) {
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }
    return '0.0.0.0';
}

function survey_read_json_body(): array
{
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > SURVEY_MAX_BODY_BYTES) {
        survey_fail(413, 'payload_too_large', 'Requisição maior que o permitido.');
    }

    $raw = file_get_contents('php://input', false, null, 0, SURVEY_MAX_BODY_BYTES + 1);
    if ($raw === false || $raw === '') {
        survey_fail(400, 'empty_body', 'Corpo da requisição vazio.');
    }
    if (strlen($raw) > SURVEY_MAX_BODY_BYTES) {
        survey_fail(413, 'payload_too_large', 'Requisição maior que o permitido.');
    }

    $data = json_decode($raw, true, 6);
    if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
        survey_fail(400, 'invalid_json', 'JSON inválido.');
    }

    return $data;
}

function survey_cut(string $text, int $maxLength): string
{
    return function_exists('mb_substr')
        ? mb_substr($text, 0, $maxLength, 'UTF-8')
        : substr($text, 0, $maxLength);
}

/** Uma linha: remove controles (inclusive quebras) e normaliza espaços. */
function survey_clean($value, int $maxLength): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value) ?? '';
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    return survey_cut($text, $maxLength);
}

function survey_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

/** DDD + número, sem o 55 (é o formato que o Admin espera em "phone"). */
function survey_phone(string $value): string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (strlen($digits) > 11 && strpos($digits, '55') === 0) {
        $digits = substr($digits, 2);
    }
    return substr($digits, 0, 11);
}

function survey_normalize(array $input): array
{
    $rawTracking = is_array($input['tracking'] ?? null) ? $input['tracking'] : [];
    $tracking = [];
    foreach (SURVEY_TRACKING_FIELDS as $field) {
        $value = survey_clean($rawTracking[$field] ?? '', SURVEY_MAX_TRACKING);
        if ($value !== '') {
            $tracking[$field] = $value;
        }
    }

    $meta = is_array($input['meta'] ?? null) ? $input['meta'] : [];
    $pain = survey_clean($input['pain'] ?? '', 40);

    return [
        'name' => survey_clean($input['name'] ?? '', SURVEY_MAX_NAME),
        'phone' => survey_phone(survey_clean($input['phone'] ?? '', 32)),
        'business' => survey_clean($input['business'] ?? '', SURVEY_MAX_BUSINESS),
        'size' => survey_clean($input['size'] ?? '', 40),
        'clients_control' => survey_clean($input['clients_control'] ?? '', 40),
        'finance_control' => survey_clean($input['finance_control'] ?? '', 40),
        'pain' => $pain,
        'pain_other' => $pain === 'outro' ? survey_clean($input['pain_other'] ?? '', SURVEY_MAX_TEXT) : '',
        'price' => survey_clean($input['price'] ?? '', 40),
        'wants_trial' => ($input['wants_trial'] ?? false) === true,
        'consent' => ($input['consent'] ?? false) === true,
        'tracking' => $tracking,
        'honeypot' => survey_clean($input['website'] ?? '', 100),
        'elapsed_ms' => (int) ($meta['elapsed_ms'] ?? 0),
        'page_url' => survey_clean($meta['page_url'] ?? '', SURVEY_MAX_TRACKING),
    ];
}

// ============================================================
// Validação (as mesmas regras de validate() em js/pesquisa-mei.js)
// ============================================================
function survey_validate(array $lead): array
{
    $errors = [];

    if (survey_length($lead['name']) < 2) {
        $errors['name'] = 'Informe seu nome.';
    }

    $digits = $lead['phone'];
    if (strlen($digits) < 10 || strlen($digits) > 11) {
        $errors['phone'] = 'Informe o WhatsApp com DDD.';
    } elseif ((int) substr($digits, 0, 2) < 11) {
        $errors['phone'] = 'DDD inválido.';
    } elseif (strlen($digits) === 11 && $digits[2] !== '9') {
        $errors['phone'] = 'Número de celular inválido.';
    }

    if (survey_length($lead['business']) < 2) {
        $errors['business'] = 'Conte qual é o seu ramo.';
    }

    $choices = [
        'size' => [SURVEY_SIZES, 'Selecione quantas pessoas trabalham com você.'],
        'clients_control' => [SURVEY_CONTROLS, 'Selecione como controla clientes e contatos.'],
        'finance_control' => [SURVEY_CONTROLS, 'Selecione como controla o financeiro.'],
        'pain' => [SURVEY_PAINS, 'Escolha o que mais dá dor de cabeça.'],
        'price' => [SURVEY_PRICES, 'Escolha uma faixa de valor.'],
    ];
    foreach ($choices as $field => [$options, $message]) {
        if (!array_key_exists($lead[$field], $options)) {
            $errors[$field] = $message;
        }
    }

    if ($lead['pain'] === 'outro' && survey_length($lead['pain_other']) < 2) {
        $errors['pain_other'] = 'Conte qual é a dor de cabeça.';
    }

    if (!$lead['consent']) {
        $errors['consent'] = 'Para enviar, é preciso concordar com a Política de Privacidade.';
    }

    return $errors;
}

// ============================================================
// Rate limiting — janela deslizante por IP, em arquivo.
// Contador próprio: a pesquisa não consome a cota do contato nem do diagnóstico.
// ============================================================
function survey_rate_limit(string $ip): bool
{
    $config = lead_config();
    if (!$config['rate_limit_enabled']) {
        return true;
    }

    $dir = storage_dir('ratelimit');
    if ($dir === null) {
        return true; // sem storage não bloqueia a resposta
    }

    $file = $dir . '/pesquisa-' . hash('sha256', $ip) . '.json';
    $now = time();
    $window = (int) $config['rate_limit_window'];
    $max = (int) $config['rate_limit_max'];

    $hits = [];
    if (is_readable($file)) {
        $decoded = json_decode((string) @file_get_contents($file), true);
        if (is_array($decoded)) {
            $hits = array_values(array_filter($decoded, static fn($ts) => is_int($ts) && ($now - $ts) < $window));
        }
    }

    if (count($hits) >= $max) {
        return false;
    }

    $hits[] = $now;
    @file_put_contents($file, json_encode($hits), LOCK_EX);

    return true;
}

// ============================================================
// Armazenamento: o mesmo JSONL dos leads e o mesmo log de integrações.
// ============================================================
function survey_store(array $record): bool
{
    $dir = storage_dir('leads');
    if ($dir === null) {
        error_log('[pesquisa] diretório de armazenamento indisponível');
        return false;
    }

    if ($record['tracking'] === []) {
        $record['tracking'] = new stdClass();
    }

    $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line === false) {
        return false;
    }

    return @file_put_contents($dir . '/' . gmdate('Y-m') . '.jsonl', $line . PHP_EOL, FILE_APPEND | LOCK_EX) !== false;
}

function survey_log_integration(string $leadId, array $crm): void
{
    if (($crm['status'] ?? '') === 'disabled') {
        return;
    }

    $dir = storage_dir('integrations');
    if ($dir === null) {
        error_log('[pesquisa] não foi possível registrar a integração da resposta ' . $leadId);
        return;
    }

    $line = json_encode([
        'lead_id' => $leadId,
        'source' => 'survey_mei',
        'at' => gmdate('c'),
        'results' => ['crm' => $crm],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($line !== false) {
        @file_put_contents($dir . '/' . gmdate('Y-m') . '.jsonl', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}

// ============================================================
// CRM (Admin DevBatista)
// ============================================================
function survey_label(array $options, string $value): string
{
    return $options[$value] ?? $value;
}

/** Uma linha para a timeline do lead. */
function survey_crm_summary(array $lead): string
{
    return 'Pesquisa MEI pelo site: ' . survey_label(SURVEY_PAINS, $lead['pain'])
        . ' · pagaria ' . survey_label(SURVEY_PRICES, $lead['price'])
        . ($lead['wants_trial'] ? ' · quer testar' : '');
}

/** Todas as respostas, uma por linha, para as observações do lead. */
function survey_crm_details(array $lead): string
{
    $pain = survey_label(SURVEY_PAINS, $lead['pain']);
    if ($lead['pain_other'] !== '') {
        $pain .= ': ' . $lead['pain_other'];
    }

    $lines = [
        'Pesquisa MEI (ferramenta de gestão)',
        'Nome: ' . $lead['name'],
        'WhatsApp: ' . $lead['phone'],
        'Ramo: ' . $lead['business'],
        'Pessoas no negócio: ' . survey_label(SURVEY_SIZES, $lead['size']),
        'Controle de clientes e contatos: ' . survey_label(SURVEY_CONTROLS, $lead['clients_control']),
        'Controle do financeiro: ' . survey_label(SURVEY_CONTROLS, $lead['finance_control']),
        'Maior dor de cabeça: ' . $pain,
        'Pagaria por mês: ' . survey_label(SURVEY_PRICES, $lead['price']),
        'Quer testar a primeira versão: ' . ($lead['wants_trial'] ? 'sim' : 'não'),
    ];

    if ($lead['tracking'] !== []) {
        $lines[] = '';
        foreach ($lead['tracking'] as $key => $value) {
            $lines[] = $key . ': ' . $value;
        }
    }

    return implode("\n", $lines);
}

function survey_send_to_crm(array $lead): array
{
    $config = lead_config();
    if (!$config['crm_enabled'] || (string) $config['crm_token'] === '') {
        return ['status' => 'disabled'];
    }

    // Mesmo contrato do formulário de contato: o Admin já sabe receber
    // "contact". "nao_sei" é uma das necessidades que ele aceita.
    $response = crm_request([
        'source' => 'contact',
        'site_id' => $lead['id'],
        'name' => $lead['name'],
        'company' => $lead['business'],
        'email' => '',
        'phone' => $lead['phone'],
        'need' => 'nao_sei',
        // Sempre true aqui (a validação barra o envio sem aceite).
        'consent' => $lead['consent'],
        'summary' => survey_crm_summary($lead),
        'details' => survey_crm_details($lead),
    ]);

    if (!$response['ok']) {
        return ['status' => 'error', 'http_code' => $response['http_code'], 'message' => $response['message']];
    }

    return [
        'status' => 'ok',
        'http_code' => $response['http_code'],
        'crm_lead_id' => (string) ($response['body']['id'] ?? ''),
        'created' => (bool) ($response['body']['created'] ?? false),
    ];
}

// ============================================================
// Fluxo
// ============================================================
try {
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
    if ($method !== 'POST') {
        header('Allow: POST');
        survey_fail(405, 'method_not_allowed', 'Método não permitido.');
    }

    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        survey_fail(415, 'unsupported_media_type', 'Envie os dados como application/json.');
    }

    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '') {
        $allowed = (array) lead_config()['allowed_origins'];
        $isLocal = (bool) preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#', $origin);
        if (!$isLocal && !in_array($origin, $allowed, true)) {
            survey_fail(403, 'forbidden_origin', 'Origem não autorizada.');
        }
    }

    $lead = survey_normalize(survey_read_json_body());

    // Honeypot e tempo mínimo: robô recebe 200 e nada é gravado nem enviado.
    if ($lead['honeypot'] !== '' || ($lead['elapsed_ms'] > 0 && $lead['elapsed_ms'] < SURVEY_MIN_ELAPSED_MS)) {
        survey_respond(200, ['ok' => true, 'data' => new stdClass()]);
    }

    $ip = survey_client_ip();
    if (!survey_rate_limit($ip)) {
        header('Retry-After: 600');
        survey_fail(429, 'rate_limited', 'Muitas tentativas. Aguarde alguns minutos e tente novamente.');
    }

    $errors = survey_validate($lead);
    if ($errors !== []) {
        survey_fail(422, 'validation_error', 'Confira as respostas.', $errors);
    }

    unset($lead['honeypot']);
    $record = [
        'id' => bin2hex(random_bytes(8)),
        'source' => 'survey_mei',
        'created_at' => gmdate('c'),
    ] + $lead + [
        'ip' => $ip,
        'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
    ];

    // Grava primeiro: nenhuma integração pode custar uma resposta.
    if (!survey_store($record)) {
        error_log('[pesquisa] falha ao gravar resposta ' . $record['id']);
    }

    survey_respond_and_continue(201, ['ok' => true, 'data' => ['lead_id' => $record['id']]]);

    try {
        $crm = survey_send_to_crm($record);
    } catch (Throwable $integrationError) {
        $crm = ['status' => 'error', 'message' => $integrationError->getMessage()];
    }
    if (($crm['status'] ?? '') === 'error') {
        error_log('[pesquisa] crm ' . $record['id'] . ': ' . ($crm['message'] ?? ''));
    }
    survey_log_integration($record['id'], $crm);

    exit;
} catch (Throwable $exception) {
    error_log('[pesquisa] ' . $exception->getMessage() . ' @ ' . $exception->getFile() . ':' . $exception->getLine());
    survey_fail(500, 'internal_error', 'Não foi possível enviar agora. Tente novamente em instantes.');
}
