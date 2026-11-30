<?php
declare(strict_types=1);
/**
 * Nexa Próspero - Impressão automática do Delivery (Catálogo de Pedidos) na cozinha.
 *
 * Configuração: Configurações gerais > "Impressão automática do pedido do delivery"
 * (business config: delivery_alerts.auto_print_kitchen).
 *
 * Ao confirmar um pedido no catálogo (checkout.php), coloca os itens na MESMA fila
 * de impressão da cozinha das Comandas (comanda_print_jobs), separados por setor
 * de impressão (grupo de impressão do produto → grupo de produção → categoria →
 * "Cozinha"), respeitando "imprimir na cozinha" do produto. Quem imprime é o
 * Agente de Impressão do Windows (ou o Monitor de impressão aberto no navegador).
 * O trabalho do pedido tem comanda_id = 0 e pedido_id = id do pedido
 * (migração db/20261130_impressao_auto_delivery_v1.sql).
 *
 * Nunca impede o pedido: qualquer falha é só registrada no log.
 */

require_once __DIR__ . '/saas_modules.php';

if (!function_exists('delivery_auto_print_column')) {
  function delivery_auto_print_column(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    if (!array_key_exists($key, $cache)) {
      try {
        $st = $pdo->prepare('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
        $st->execute([$table, $column]);
        $cache[$key] = (bool)$st->fetchColumn();
      } catch (Throwable $e) {
        $cache[$key] = false;
      }
    }
    return $cache[$key];
  }
}

if (!function_exists('delivery_auto_print_ready')) {
  /** A fila da cozinha aceita pedidos do catálogo (migração aplicada) e a empresa tem Comandas? */
  function delivery_auto_print_ready(PDO $pdo, int $companyId): bool {
    if ($companyId <= 0 || !delivery_auto_print_column($pdo, 'comanda_print_jobs', 'pedido_id')) return false;
    if (function_exists('saas_company_has_module')) {
      try { return (bool)saas_company_has_module($pdo, $companyId, 'comandas'); } catch (Throwable $e) { return false; }
    }
    return true;
  }
}

if (!function_exists('delivery_auto_print_enabled')) {
  function delivery_auto_print_enabled(PDO $pdo, int $companyId, ?array $biz = null): bool {
    if ($biz === null) {
      if (!function_exists('load_business_config')) return false;
      try { $biz = load_business_config($companyId); } catch (Throwable $e) { return false; }
    }
    return !empty($biz['delivery_alerts']['auto_print_kitchen']) && delivery_auto_print_ready($pdo, $companyId);
  }
}

if (!function_exists('delivery_auto_print_queue')) {
  /**
   * Coloca o pedido na fila da cozinha (um trabalho por setor).
   * $force = false: não repete se o pedido já tiver trabalhos na fila.
   * Devolve quantos trabalhos foram criados.
   */
  function delivery_auto_print_queue(PDO $pdo, int $companyId, int $pedidoId, bool $force = false): int {
    if ($companyId <= 0 || $pedidoId <= 0 || !delivery_auto_print_ready($pdo, $companyId)) return 0;

    $st = $pdo->prepare('SELECT id FROM pedidos WHERE company_id = ? AND id = ? LIMIT 1');
    $st->execute([$companyId, $pedidoId]);
    if (!$st->fetchColumn()) return 0;

    if (!$force) {
      $st = $pdo->prepare('SELECT COUNT(*) FROM comanda_print_jobs WHERE company_id = ? AND pedido_id = ?');
      $st->execute([$companyId, $pedidoId]);
      if ((int)$st->fetchColumn() > 0) return 0;
    }

    $groupParts = [];
    if (delivery_auto_print_column($pdo, 'produtos', 'grupo_impressao')) $groupParts[] = "NULLIF(TRIM(p.grupo_impressao),'')";
    if (delivery_auto_print_column($pdo, 'produtos', 'grupo_producao')) $groupParts[] = "NULLIF(TRIM(p.grupo_producao),'')";
    $groupParts[] = "NULLIF(TRIM(p.categoria),'')";
    $groupParts[] = "'Cozinha'";
    $kitchenFilter = delivery_auto_print_column($pdo, 'produtos', 'imprimir_cozinha') ? ' AND COALESCE(p.imprimir_cozinha,1) = 1' : '';
    $st = $pdo->prepare('SELECT pi.id, COALESCE(' . implode(', ', $groupParts) . ') AS group_name
      FROM pedido_itens pi
      LEFT JOIN produtos p ON p.company_id = pi.company_id AND p.id = pi.produto_id
      WHERE pi.company_id = ? AND pi.pedido_id = ?' . $kitchenFilter . '
      ORDER BY pi.id ASC');
    $st->execute([$companyId, $pedidoId]);

    $groups = [];
    foreach (($st->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
      $group = trim((string)($row['group_name'] ?? '')) ?: 'Cozinha';
      $group = function_exists('mb_substr') ? mb_substr($group, 0, 120, 'UTF-8') : substr($group, 0, 120);
      $key = function_exists('mb_strtolower') ? mb_strtolower($group, 'UTF-8') : strtolower($group);
      if (!isset($groups[$key])) $groups[$key] = ['name' => $group, 'ids' => []];
      $groups[$key]['ids'][] = (int)$row['id'];
    }
    if (!$groups) return 0;

    $printerSt = null;
    try { $printerSt = $pdo->prepare('SELECT printer_name FROM comanda_printer_groups WHERE company_id = ? AND name = ? AND is_active = 1 LIMIT 1'); } catch (Throwable $e) { $printerSt = null; }
    $ins = $pdo->prepare("INSERT INTO comanda_print_jobs
      (company_id, comanda_id, public_order_id, pedido_id, group_name, printer_name, item_ids_json, status, attempts, next_attempt_at, created_at)
      VALUES (?, 0, NULL, ?, ?, NULLIF(?,''), ?, 'PENDENTE', 0, NOW(), NOW())");
    $created = 0;
    foreach ($groups as $g) {
      $printer = '';
      if ($printerSt) {
        try { $printerSt->execute([$companyId, $g['name']]); $printer = trim((string)($printerSt->fetchColumn() ?: '')); } catch (Throwable $e) { $printer = ''; }
      }
      $ins->execute([$companyId, $pedidoId, $g['name'], $printer, json_encode(array_values($g['ids']))]);
      $created++;
    }
    return $created;
  }
}

if (!function_exists('delivery_auto_print_after_order')) {
  /** Chamado pelo checkout do catálogo depois de gravar o pedido. Nunca lança erro. */
  function delivery_auto_print_after_order(PDO $pdo, int $companyId, int $pedidoId, ?array $biz = null): void {
    try {
      if (!delivery_auto_print_enabled($pdo, $companyId, $biz)) return;
      delivery_auto_print_queue($pdo, $companyId, $pedidoId, false);
    } catch (Throwable $e) {
      error_log('[Nexa impressão automática delivery] empresa ' . $companyId . ', pedido ' . $pedidoId . ': ' . $e->getMessage());
    }
  }
}

if (!function_exists('delivery_print_job_pedido_items')) {
  /**
   * Itens de um trabalho de impressão do Delivery no mesmo formato dos itens de
   * comanda (nome, qtd, observacao, created_at), para o agente, o monitor e a
   * página de impressão da cozinha.
   */
  function delivery_print_job_pedido_items(PDO $pdo, int $companyId, array $job): array {
    $pedidoId = (int)($job['pedido_id'] ?? 0);
    $ids = json_decode((string)($job['item_ids_json'] ?? '[]'), true);
    $ids = array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : []))));
    if ($pedidoId <= 0 || !$ids) return [];
    $obsCol = '';
    foreach (['complemento', 'observacao', 'obs', 'observacoes', 'adicionais', 'observacao_item'] as $c) {
      if (delivery_auto_print_column($pdo, 'pedido_itens', $c)) { $obsCol = $c; break; }
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare('SELECT pi.id, pi.produto_id, pi.qtd, ' . ($obsCol !== '' ? 'pi.`' . $obsCol . '`' : "''") . ' AS obs_item, p.nome AS produto_nome
      FROM pedido_itens pi
      LEFT JOIN produtos p ON p.company_id = pi.company_id AND p.id = pi.produto_id
      WHERE pi.company_id = ? AND pi.pedido_id = ? AND pi.id IN (' . $ph . ') ORDER BY pi.id ASC');
    $st->execute(array_merge([$companyId, $pedidoId], $ids));
    $out = [];
    foreach (($st->fetchAll(PDO::FETCH_ASSOC) ?: []) as $it) {
      $out[] = [
        'id' => (int)$it['id'],
        'nome' => trim((string)($it['produto_nome'] ?? '')) !== '' ? (string)$it['produto_nome'] : ('Produto #' . (int)($it['produto_id'] ?? 0)),
        'qtd' => (float)($it['qtd'] ?? 0),
        'observacao' => trim((string)($it['obs_item'] ?? '')),
        'created_at' => (string)($job['created_at'] ?? ''),
      ];
    }
    return $out;
  }
}

if (!function_exists('delivery_print_job_pedido_header')) {
  /** Completa o trabalho do Delivery com "DELIVERY nº" e o cliente, nos campos usados pela fila das comandas. */
  function delivery_print_job_pedido_header(PDO $pdo, int $companyId, array $job): array {
    $pedidoId = (int)($job['pedido_id'] ?? 0);
    if ($pedidoId <= 0) return $job;
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE company_id = ? AND id = ? LIMIT 1');
    $st->execute([$companyId, $pedidoId]);
    $pedido = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $numero = $pedidoId;
    if ($pedido) {
      if (function_exists('company_sequence_display')) $numero = company_sequence_display($pedido, 'pedidos');
      elseif ((int)($pedido['numero_pedido'] ?? 0) > 0) $numero = (int)$pedido['numero_pedido'];
    }
    $job['comanda_codigo'] = 'DELIVERY ' . $numero;
    $job['comanda_nome'] = '';
    $job['customer_name'] = (string)($pedido['nome_cliente'] ?? '');
    $job['customer_phone'] = (string)($pedido['whatsapp'] ?? '');
    return $job;
  }
}
