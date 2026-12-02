<?php
declare(strict_types=1);
/**
 * Nexa Brain com IA — API da tela (POST JSON + token).
 * Ações: perguntar (pergunta livre), nova (esquece a conversa), analise (Análise do dia),
 * alerta (Explicar com IA). Permissão "brain_ia" (o administrador da empresa sempre pode).
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/brain_ia.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$out = static function (array $data, int $code = 200): void {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(['ok' => false, 'answer' => 'Método não permitido.'], 405);
$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];
try {
  brain_actions_csrf_check((string)($input['csrf'] ?? ''), 'brain_ia');
} catch (Throwable $e) {
  $out(['ok' => false, 'answer' => $e->getMessage()], 403);
}

$companyId = (int)COMPANY_ID;
$ctx = bia_ctx_session($pdo, $companyId);
if (!$ctx) $out(['ok' => false, 'answer' => 'Sessão expirada. Entre novamente.'], 401);
$action = (string)($input['action'] ?? 'perguntar');
@set_time_limit(150);

$histKey = 'bia_hist_' . $companyId;
if ($action === 'nova') {
  unset($_SESSION[$histKey]);
  $out(['ok' => true]);
}

// Libera a sessão durante a chamada à IA (outras abas não ficam travadas).
$hist = is_array($_SESSION[$histKey] ?? null) ? $_SESSION[$histKey] : [];
session_write_close();

if ($action === 'perguntar') {
  $q = trim((string)($input['question'] ?? ''));
  $r = bia_perguntar($pdo, $companyId, $ctx, $q, $hist, 'WEB');
  if ($r['ok']) {
    $hist[] = ['q' => mb_substr($q, 0, 1000, 'UTF-8'), 'a' => mb_substr((string)$r['answer'], 0, 3000, 'UTF-8')];
    @session_start();
    $_SESSION[$histKey] = array_slice($hist, -6);
    session_write_close();
  }
  $out($r);
}
if ($action === 'analise') {
  $out(bia_analise_dia($pdo, $companyId, $ctx, !empty($input['force'])));
}
if ($action === 'alerta') {
  $out(bia_explicar_alerta($pdo, $companyId, $ctx, (int)($input['id'] ?? 0), !empty($input['force'])));
}
$out(['ok' => false, 'answer' => 'Ação desconhecida.'], 400);
