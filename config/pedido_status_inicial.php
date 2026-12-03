<?php
declare(strict_types=1);

/*
 * Status do pedido "Incompleto" e status inicial dos pedidos do Pedido PDV
 * com tipo Retirada/Entrega.
 *
 * - "incompleto" é um status de pedido em andamento (antes do "aberto"): o pedido foi
 *   lançado, mas ainda vai ser completado. Conta como pedido em aberto (reserva de
 *   estoque, painéis) e aparece no botão "Pedidos em andamento" da Consulta de Pedidos.
 * - Só é oferecido quando a coluna pedidos.status aceita o valor
 *   (migração db/20261203_pedido_status_incompleto_v1.sql troca ENUM por VARCHAR).
 * - O status inicial vem de Configurações gerais (business config `pdv_order_status.default`,
 *   padrão "aberto") e pode ser trocado na tela do Pedido PDV, campo Status.
 */

if (!function_exists('pedido_status_incompleto_ready')) {
  /** A coluna pedidos.status aceita "incompleto"? (memória por requisição) */
  function pedido_status_incompleto_ready(?PDO $pdo = null): bool {
    static $cache = null;
    if ($cache !== null) return $cache;
    if (!$pdo) { global $pdo; }
    if (!$pdo instanceof PDO) return $cache = false;
    try {
      $st = $pdo->prepare("SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pedidos' AND COLUMN_NAME = 'status' LIMIT 1");
      $st->execute();
      $col = $st->fetch(PDO::FETCH_ASSOC);
      if (!$col) return $cache = false;
      $type = strtolower((string)($col['DATA_TYPE'] ?? ''));
      if ($type === 'enum') return $cache = (stripos((string)($col['COLUMN_TYPE'] ?? ''), "'incompleto'") !== false);
      if (in_array($type, ['varchar', 'char', 'text', 'tinytext', 'mediumtext'], true)) {
        $len = (int)($col['CHARACTER_MAXIMUM_LENGTH'] ?? 0);
        return $cache = ($len === 0 || $len >= 10);
      }
      return $cache = false;
    } catch (Throwable $e) {
      return $cache = false;
    }
  }
}

if (!function_exists('pedido_status_all')) {
  /** Todos os status de pedido na ordem do fluxo ("incompleto" só quando o banco aceita). */
  function pedido_status_all(?PDO $pdo = null): array {
    $list = ['aberto', 'confirmado', 'em_producao', 'saiu_entrega', 'finalizado', 'cancelado'];
    if (pedido_status_incompleto_ready($pdo)) array_unshift($list, 'incompleto');
    return $list;
  }
}

if (!function_exists('pedido_status_inicial_opcoes')) {
  /** Status que um pedido de Retirada/Entrega do Pedido PDV pode ter ao ser gravado. */
  function pedido_status_inicial_opcoes(?PDO $pdo = null): array {
    $out = [];
    foreach (['incompleto', 'aberto', 'confirmado', 'em_producao', 'saiu_entrega'] as $s) {
      if ($s === 'incompleto' && !pedido_status_incompleto_ready($pdo)) continue;
      $out[$s] = function_exists('fmt_status') ? fmt_status($s) : $s;
    }
    return $out;
  }
}

if (!function_exists('pedido_status_inicial_padrao')) {
  /** Status inicial configurado em Configurações gerais (padrão "aberto"). */
  function pedido_status_inicial_padrao(?PDO $pdo, array $biz): string {
    $v = strtolower(trim((string)($biz['pdv_order_status']['default'] ?? 'aberto')));
    return array_key_exists($v, pedido_status_inicial_opcoes($pdo)) ? $v : 'aberto';
  }
}

if (!function_exists('pedido_status_inicial_resolver')) {
  /**
   * Status de um pedido novo do Pedido PDV com tipo Retirada/Entrega.
   * Só usa o campo da tela quando o formulário traz o marcador `order_status_form`
   * (os outros caminhos que gravam pedido continuam como antes: "aberto").
   */
  function pedido_status_inicial_resolver(?PDO $pdo, array $biz, array $post): string {
    if (empty($post['order_status_form'])) return 'aberto';
    $opcoes = pedido_status_inicial_opcoes($pdo);
    $v = strtolower(trim((string)($post['order_status'] ?? '')));
    if ($v !== '' && array_key_exists($v, $opcoes)) return $v;
    return pedido_status_inicial_padrao($pdo, $biz);
  }
}
