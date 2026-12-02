<?php
declare(strict_types=1);

// Rotinas e Tarefas: ações rápidas em JSON (arrastar o cartão no Quadro da equipe; marcar item do checklist).
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/tarefas_module.php';
require_once __DIR__ . '/_tarefas.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') tf_json(['ok' => false, 'message' => 'Use POST.'], 405);
if (defined('MULTI_COMPANY_CONTEXT_VALID') && MULTI_COMPANY_CONTEXT_VALID === true && defined('MULTI_COMPANY_CONTEXT_ID') && (int)MULTI_COMPANY_CONTEXT_ID !== (int)COMPANY_ID) {
  tf_json(['ok' => false, 'message' => 'Rotinas e Tarefas trabalha só com a empresa em que você entrou.'], 403);
}
if (!tf_perm($pdo, 'tarefas') && !tf_perm($pdo, 'tarefas_equipe')) tf_json(['ok' => false, 'message' => 'Sem permissão.'], 403);
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
$cid = (int)COMPANY_ID;
$uid = tf_user_id();
try {
  if ($uid <= 0) throw new RuntimeException('Sessão inválida. Entre novamente.');
  if (!tf_ready($pdo)) throw new RuntimeException('Rotinas e Tarefas ainda não foi instalado no banco.');
  tf_csrf_check();
  $action = (string)($_POST['action'] ?? '');
  $id = (int)($_POST['id'] ?? 0);
  if ($action === 'status') {
    $msg = tf_set_status($pdo, $cid, $uid, tf_is_gestor($pdo, $cid), $id, (string)($_POST['status'] ?? ''));
    tf_json(['ok' => true, 'message' => $msg]);
  }
  if ($action === 'item') {
    $r = tf_item_set($pdo, $cid, $uid, tf_is_gestor($pdo, $cid), $id, (int)($_POST['item'] ?? 0), !empty($_POST['feito']), null);
    tf_json(['ok' => true] + $r);
  }
  throw new RuntimeException('Ação inválida.');
} catch (Throwable $e) {
  if (!($e instanceof RuntimeException)) error_log('[tarefas_api] ' . $e->getMessage());
  tf_json(['ok' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Não foi possível gravar.'], 400);
}
