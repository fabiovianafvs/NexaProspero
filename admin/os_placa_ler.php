<?php
declare(strict_types=1);

/**
 * Leitura da placa do veículo por foto (pesquisa da O.S. Mobile).
 * Recebe a foto já reduzida pelo navegador e pede à IA (Agentes de IA da empresa) só a placa.
 * Não grava a foto: ela vai para a IA e é descartada. Responde JSON.
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/os_module.php';
require_once __DIR__ . '/../config/ia_module.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function os_placa_json(array $data, int $status = 200): void {
  http_response_code($status);
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit;
}

$pdo = os_db();
$companyId = os_company_id();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') os_placa_json(['ok' => false, 'message' => 'Use POST.'], 405);
if ($companyId <= 0 || !os_module_enabled($pdo, $companyId)) os_placa_json(['ok' => false, 'message' => 'Módulo Ordem de Serviço não habilitado.'], 403);
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
$token = (string)($_SESSION['os_placa_csrf'] ?? '');
if ($token === '' || !hash_equals($token, (string)($_POST['csrf'] ?? ''))) os_placa_json(['ok' => false, 'message' => 'Sessão expirada. Recarregue a página.'], 403);

$reason = ia_unavailable_reason($pdo, $companyId);
if ($reason !== '') os_placa_json(['ok' => false, 'ia' => false, 'message' => $reason]);

// Limite simples por sessão: até 30 leituras a cada 10 minutos.
$now = time();
$hits = array_values(array_filter((array)($_SESSION['os_placa_hits'] ?? []), static function ($t) use ($now) { return (int)$t > $now - 600; }));
if (count($hits) >= 30) os_placa_json(['ok' => false, 'message' => 'Muitas leituras seguidas. Aguarde alguns minutos.'], 429);
$hits[] = $now;
$_SESSION['os_placa_hits'] = $hits;
session_write_close();

$file = $_FILES['foto'] ?? null;
if (!is_array($file) || (int)($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
  os_placa_json(['ok' => false, 'message' => 'Foto não recebida. Tente de novo.'], 422);
}
if ((int)$file['size'] <= 0 || (int)$file['size'] > 4 * 1024 * 1024) os_placa_json(['ok' => false, 'message' => 'Foto grande demais.'], 422);
$info = @getimagesize((string)$file['tmp_name']);
$mime = is_array($info) ? (string)($info['mime'] ?? '') : '';
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) os_placa_json(['ok' => false, 'message' => 'Envie uma foto (JPG, PNG ou WEBP).'], 422);
$data = base64_encode((string)file_get_contents((string)$file['tmp_name']));

$system = 'Você lê placas de veículos brasileiros em fotos. Formatos válidos: antigo AAA9999 (3 letras e 4 números) '
  . 'e Mercosul AAA9A99 (3 letras, 1 número, 1 letra, 2 números). Devolva a placa só com letras maiúsculas e números, '
  . 'sem hífen nem espaço. Ignore textos como BRASIL, nome de cidade, adesivos e a marca do carro. Se houver mais de uma '
  . 'placa, escolha a maior e mais nítida. Se não der para ler a placa com segurança, responda encontrou=false.';
$schema = [
  'type' => 'object', 'additionalProperties' => false, 'required' => ['encontrou', 'placa'],
  'properties' => [
    'encontrou' => ['type' => 'boolean'],
    'placa' => ['type' => 'string'],
  ],
];
$content = [
  ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $data]],
  ['type' => 'text', 'text' => 'Qual é a placa deste veículo?'],
];

try {
  $res = ia_claude_json($pdo, $companyId, 'leitura_placa', $system, 'Qual é a placa deste veículo?', $schema, [
    'content' => $content, 'max_tokens' => 300, 'timeout' => 40, 'ref' => 'os_placa',
  ]);
} catch (Throwable $e) {
  os_placa_json(['ok' => false, 'message' => $e->getMessage()]);
}

$plate = os_vehicle_normalize_plate((string)($res['placa'] ?? ''));
if (empty($res['encontrou']) || !preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $plate)) {
  os_placa_json(['ok' => true, 'placa' => '', 'message' => 'Não consegui ler a placa. Aproxime a câmera da placa e tente de novo, ou digite.']);
}
os_placa_json(['ok' => true, 'placa' => $plate]);
