<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_fiscal.php';
require_once __DIR__ . '/../config/accounting_module.php';
require_once __DIR__ . '/../config/inventory_ui.php';

// Relatórios fiscais > Inventário. As telas (lista, gerar, editar custos, finalizar e excluir) são as mesmas
// da Central do Contador > Inventário (config/inventory_ui.php) e usam as mesmas tabelas.
$cid = (int)COMPANY_ID;
$err = '';
$self = 'fiscal_relatorio_inventario.php';

// Endereços antigos (action=view&id= / action=new).
$legacy = strtolower(trim((string)($_GET['action'] ?? '')));
if ($legacy === 'view' && (int)($_GET['id'] ?? 0) > 0) { header('Location: ' . $self . '?inv=' . (int)$_GET['id']); exit; }
if ($legacy === 'new') { header('Location: ' . $self . '?novo=1'); exit; }

try {
  accounting_ensure_schema($pdo);
  inventory_ensure_schema($pdo);
} catch (Throwable $e) {
  $err = $e->getMessage();
}

$formPost = [];
$view = $_GET;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $postAction = (string)($_POST['action'] ?? '');
  $isJson = $postAction === 'inv_save_costs';
  try {
    if ($err !== '') throw new RuntimeException($err);
    accounting_csrf_check((string)($_POST['csrf'] ?? ''), 'admin_inventory');
    $userId = function_exists('auth_user_id') ? (int)auth_user_id() : 0;
    $userName = '';
    if ($userId > 0) {
      try {
        $st = $pdo->prepare('SELECT name FROM users WHERE id=? LIMIT 1');
        $st->execute([$userId]);
        $userName = (string)($st->fetchColumn() ?: '');
      } catch (Throwable $e) {}
    }
    $res = inventory_ui_handle($pdo, $cid, $_POST, ['name' => $userName, 'origin' => 'NEXA', 'user_id' => $userId]);
    if ($res['type'] === 'json') {
      while (ob_get_level() > 0) @ob_end_clean();
      header('Content-Type: application/json; charset=UTF-8');
      echo json_encode(['ok' => true, 'data' => $res['data']], JSON_UNESCAPED_UNICODE);
      exit;
    }
    header('Location: ' . inventory_ui_url($self, array_merge((array)$res['q'], ['ok' => (string)$res['msg']])));
    exit;
  } catch (Throwable $e) {
    if ($isJson) {
      while (ob_get_level() > 0) @ob_end_clean();
      http_response_code(422);
      header('Content-Type: application/json; charset=UTF-8');
      echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
      exit;
    }
    $err = $e->getMessage();
    if ($postAction === 'inv_generate') { $formPost = $_POST; $view = ['novo' => 1]; }
    elseif ((int)($_POST['inventory_id'] ?? 0) > 0) { $view = ['inv' => (int)$_POST['inventory_id']]; }
  }
}

fiscal_admin_start('Relatório Fiscal - Inventário', 'fiscal_inventario');
fiscal_page_header(
  'Inventário de Estoque',
  'Gere o inventário da data, corrija os custos que vieram zerados ou errados e finalize. O mesmo inventário aparece para o contador na Central do Contador.',
  [['label' => 'Relatórios fiscais', 'href' => 'fiscal_relatorios.php', 'class' => 'btn']]
);
fiscal_report_tabs('fiscal_inventario');
fiscal_flash();
if ($err !== '') echo '<div class="msg err">' . fiscal_h($err) . '</div>';
echo '<style>' . inventory_ui_css() . '</style>';
try {
  inventory_ui_render([
    'pdo' => $pdo,
    'company' => $cid,
    'base' => $self,
    'hidden' => ['csrf' => accounting_csrf_token('admin_inventory')],
    'pdf' => static fn(int $id, bool $download): string => 'fiscal_inventario_pdf.php?id=' . $id . ($download ? '&download=1' : ''),
    'query' => $view,
    'post' => $formPost,
    'other_side' => 'pelo contador na Central do Contador',
  ]);
} catch (Throwable $e) {
  echo '<div class="msg err">' . fiscal_h($e->getMessage()) . '</div>';
}
fiscal_admin_end();
