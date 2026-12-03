<?php
declare(strict_types=1);
/**
 * Nexa Próspero - Pedidos em andamento (status "Incompleto").
 * Somente leitura: devolve em JSON os pedidos Incompletos da empresa de login, com os
 * itens, para os "post-its" do botão "Pedidos em andamento" da Consulta de Pedidos.
 * A troca de status continua pelo pedido_status.php (mesmas regras e avisos).
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/company_sequences.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function andamento_out(array $data, int $code = 200): void {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}

$companyId = (int)COMPANY_ID;
if (defined('MULTI_COMPANY_CONTEXT_VALID') && MULTI_COMPANY_CONTEXT_VALID === true
    && defined('MULTI_COMPANY_CONTEXT_ID') && (int)MULTI_COMPANY_CONTEXT_ID !== $companyId) {
  andamento_out(['ok' => false, 'message' => 'Os Pedidos em andamento não estão disponíveis no contexto Multiempresa (F11).'], 403);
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

$limit = 400;
try {
  $sellerJoin = '';
  $sellerSel = "'' AS vendedor_nome";
  if ($hasCol('pedidos', 'seller_id')) {
    $sellerJoin = ' LEFT JOIN finance_people sp ON sp.id = pe.seller_id AND sp.company_id = pe.company_id';
    $sellerSel = 'sp.name AS vendedor_nome';
  }
  $st = $pdo->prepare("SELECT pe.*, {$sellerSel} FROM pedidos pe{$sellerJoin}
    WHERE pe.company_id = ? AND pe.status = 'incompleto'
    ORDER BY pe.created_at ASC, pe.id ASC
    LIMIT {$limit}");
  $st->execute([$companyId]);
  $orders = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
  error_log('[Pedidos em andamento] ' . $e->getMessage());
  andamento_out(['ok' => false, 'message' => 'Não foi possível carregar os pedidos. Tente novamente.'], 500);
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
      $name = trim((string)($it['produto_nome'] ?? ''));
      if ($name === '') $name = trim((string)($it['nome'] ?? $it['produto'] ?? ''));
      $items[(int)$it['pedido_id']][] = [
        'n' => $name !== '' ? $name : ('Produto #' . (int)($it['produto_id'] ?? 0)),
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
  $tipo = strtolower(trim((string)($o['tipo_entrega'] ?? '')));
  $out[] = [
    'id' => $id,
    'no' => (string)company_sequence_display($o, 'pedidos'),
    'cl' => trim((string)($o['nome_cliente'] ?? '')) ?: 'Cliente',
    'wa' => (string)($o['whatsapp'] ?? ''),
    'pg' => trim((string)($o['forma_pagamento'] ?? '')),
    'tp' => $tipo,
    'ad' => $tipo === 'entrega' ? $addr : '',
    'ob' => trim((string)($o['observacoes'] ?? $o['observacao'] ?? '')),
    'vd' => trim((string)($o['vendedor_nome'] ?? '')),
    'tx' => (float)($o['taxa_entrega'] ?? 0),
    'tt' => (float)($o['total'] ?? 0),
    'hr' => date(date('Y-m-d', $created) === date('Y-m-d', $now) ? 'H:i' : 'd/m H:i', $created),
    'min' => max(0, (int)floor(($now - $created) / 60)),
    'pv' => $prev,
    'it' => $items[$id] ?? [],
  ];
}

andamento_out(['ok' => true, 'limite' => count($orders) >= $limit, 'agora' => date('H:i:s'), 'pedidos' => $out]);
