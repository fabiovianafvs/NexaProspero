<?php
declare(strict_types=1);
/**
 * Nexa Próspero - Kanban dos pedidos do Delivery (Catálogo de Pedidos).
 * Somente leitura: devolve em JSON os pedidos de origem "delivery" da empresa
 * de login, com os itens, para o modal da Consulta de Pedidos.
 * A troca de status continua pelo pedido_status.php (mesmas regras e avisos).
 *
 * Colunas em andamento (aberto, confirmado, em produção, saiu p/ entrega):
 * pedidos dos últimos 30 dias. Finalizados/cancelados: só do período escolhido.
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/company_sequences.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function kanban_out(array $data, int $code = 200): void {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}

$companyId = (int)COMPANY_ID;
if (defined('MULTI_COMPANY_CONTEXT_VALID') && MULTI_COMPANY_CONTEXT_VALID === true
    && defined('MULTI_COMPANY_CONTEXT_ID') && (int)MULTI_COMPANY_CONTEXT_ID !== $companyId) {
  kanban_out(['ok' => false, 'message' => 'O Kanban do Delivery não está disponível no contexto Multiempresa (F11).'], 403);
}

$hasCol = static function (string $table, string $col) use ($pdo): bool {
  try {
    $st = $pdo->prepare('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
    $st->execute([$table, $col]);
    return (bool)$st->fetchColumn();
  } catch (Throwable $e) {
    return false;
  }
};

if (!$hasCol('pedidos', 'source')) {
  kanban_out(['ok' => false, 'message' => 'Esta base ainda não identifica a origem dos pedidos (coluna source).'], 200);
}

$days = (int)($_GET['dias'] ?? 1);
if (!in_array($days, [1, 3, 7, 30], true)) $days = 1;
$doneFrom = (new DateTimeImmutable('today'))->modify('-' . ($days - 1) . ' days')->format('Y-m-d 00:00:00');
$activeFrom = (new DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d 00:00:00');

// Filtro de período escolhido na tela (opcional): pela data do pedido ou pela
// data prevista de entrega. Com período informado, vale para todas as colunas.
$dateType = (string)($_GET['tipo'] ?? '') === 'entrega' ? 'entrega' : 'pedido';
$validDate = static function ($v): string {
  $v = trim((string)$v);
  return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : '';
};
$dateFrom = $validDate($_GET['de'] ?? '');
$dateTo = $validDate($_GET['ate'] ?? '');
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) { $tmp = $dateFrom; $dateFrom = $dateTo; $dateTo = $tmp; }
$customPeriod = $dateFrom !== '' || $dateTo !== '';
if ($customPeriod && $dateType === 'entrega' && !$hasCol('pedidos', 'scheduled_delivery_date')) {
  kanban_out(['ok' => false, 'message' => 'Esta base ainda não tem a data prevista de entrega nos pedidos.'], 200);
}

try {
  if ($customPeriod) {
    $where = ["company_id = ?", "source = 'delivery'"];
    $params = [$companyId];
    if ($dateType === 'entrega') {
      if ($dateFrom !== '') { $where[] = 'scheduled_delivery_date >= ?'; $params[] = $dateFrom; }
      if ($dateTo !== '') { $where[] = 'scheduled_delivery_date <= ?'; $params[] = $dateTo; }
      $order = 'scheduled_delivery_date ASC, created_at ASC, id ASC';
    } else {
      if ($dateFrom !== '') { $where[] = 'created_at >= ?'; $params[] = $dateFrom . ' 00:00:00'; }
      if ($dateTo !== '') { $where[] = 'created_at < ?'; $params[] = (new DateTimeImmutable($dateTo))->modify('+1 day')->format('Y-m-d 00:00:00'); }
      $order = 'created_at ASC, id ASC';
    }
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $order . ' LIMIT 600');
    $st->execute($params);
  } else {
    $st = $pdo->prepare("SELECT * FROM pedidos
      WHERE company_id = ? AND source = 'delivery'
        AND ((status IN ('aberto','confirmado','em_producao','saiu_entrega') AND created_at >= ?)
          OR (status IN ('finalizado','cancelado') AND created_at >= ?))
      ORDER BY created_at ASC, id ASC
      LIMIT 600");
    $st->execute([$companyId, $activeFrom, $doneFrom]);
  }
  $orders = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
  error_log('[Kanban delivery] ' . $e->getMessage());
  kanban_out(['ok' => false, 'message' => 'Não foi possível carregar os pedidos. Tente novamente.'], 500);
}

// Itens dos pedidos (uma consulta só).
$items = [];
if ($orders) {
  $ids = array_map(static fn($o) => (int)$o['id'], $orders);
  $ph = implode(',', array_fill(0, count($ids), '?'));
  try {
    $sti = $pdo->prepare("SELECT pi.*, p.nome AS produto_nome FROM pedido_itens pi
      LEFT JOIN produtos p ON p.id = pi.produto_id AND p.company_id = pi.company_id
      WHERE pi.company_id = ? AND pi.pedido_id IN ($ph) ORDER BY pi.id ASC");
    $sti->execute(array_merge([$companyId], $ids));
    foreach (($sti->fetchAll(PDO::FETCH_ASSOC) ?: []) as $it) {
      $obs = '';
      foreach (['complemento', 'observacao', 'obs', 'observacoes', 'adicionais', 'observacao_item'] as $k) {
        if (isset($it[$k]) && trim((string)$it[$k]) !== '') { $obs = trim((string)$it[$k]); break; }
      }
      $items[(int)$it['pedido_id']][] = [
        'n' => trim((string)($it['produto_nome'] ?? '')) !== '' ? (string)$it['produto_nome'] : ('Produto #' . (int)($it['produto_id'] ?? 0)),
        'q' => (float)($it['qtd'] ?? 0),
        't' => (float)($it['total'] ?? ((float)($it['qtd'] ?? 0) * (float)($it['preco_unit'] ?? 0))),
        'o' => $obs,
      ];
    }
  } catch (Throwable $e) {
    $items = [];
  }
}

$now = time();
$out = [];
foreach ($orders as $o) {
  $id = (int)$o['id'];
  $created = strtotime((string)($o['created_at'] ?? '')) ?: $now;
  $addr = trim((string)($o['endereco'] ?? ''));
  foreach (['numero' => ', ', 'complemento' => ' - ', 'bairro' => ' - '] as $k => $sep) {
    $v = trim((string)($o[$k] ?? ''));
    if ($v !== '' && stripos($addr, $v) === false) $addr .= ($addr !== '' ? $sep : '') . $v;
  }
  $prev = '';
  if (!empty($o['scheduled_delivery_date'])) {
    $prev = date('d/m', strtotime((string)$o['scheduled_delivery_date']));
    if (!empty($o['scheduled_delivery_time'])) $prev .= ' ' . substr((string)$o['scheduled_delivery_time'], 0, 5);
  }
  $out[] = [
    'id' => $id,
    'no' => (string)company_sequence_display($o, 'pedidos'),
    'st' => (string)($o['status'] ?? 'aberto'),
    'cl' => trim((string)($o['nome_cliente'] ?? '')) ?: 'Cliente',
    'wa' => (string)($o['whatsapp'] ?? ''),
    'pg' => trim((string)($o['forma_pagamento'] ?? '')),
    'en' => function_exists('mb_convert_case') ? mb_convert_case(trim((string)($o['tipo_entrega'] ?? '')), MB_CASE_TITLE, 'UTF-8') : ucfirst(trim((string)($o['tipo_entrega'] ?? ''))),
    'ad' => $addr,
    'ob' => trim((string)($o['observacoes'] ?? '')),
    'tx' => (float)($o['taxa_entrega'] ?? 0),
    'tt' => (float)($o['total'] ?? 0),
    'hr' => date(date('Y-m-d', $created) === date('Y-m-d', $now) ? 'H:i' : 'd/m H:i', $created),
    'min' => max(0, (int)floor(($now - $created) / 60)),
    'pv' => $prev,
    'pvd' => !empty($o['scheduled_delivery_date']) ? (string)$o['scheduled_delivery_date'] . ' ' . substr((string)($o['scheduled_delivery_time'] ?? '00:00'), 0, 5) : '',
    'it' => $items[$id] ?? [],
  ];
}

kanban_out(['ok' => true, 'dias' => $days, 'periodo' => $customPeriod, 'tipo' => $dateType, 'limite' => count($orders) >= 600, 'agora' => date('H:i:s'), 'pedidos' => $out]);
