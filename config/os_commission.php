<?php
/**
 * Comissão por item da O.S. (relatório Comissão de vendedores).
 *
 * Regra: cada item da O.S. tem um Vendedor/Técnico (seller_person_id ou, nos antigos,
 * technician_person_id). O percentual vem do cadastro do produto/serviço
 * (produtos.commission_percent); se estiver em branco, vale o "Comissão do vendedor (%)"
 * da pessoa (finance_people.seller_commission_percent). Sem nenhum dos dois = sem comissão.
 * Base = valor do item menos a parte proporcional do desconto geral da O.S. (acréscimo não entra).
 *
 * No faturamento (os_commission_freeze) a comissão é gravada no próprio item
 * (os_order_items.commission_*), para mudar o percentual depois não alterar O.S. já faturadas.
 * O.S. faturadas antes da migração são calculadas na hora com os percentuais atuais.
 * Sem a migração db/20261201_comissao_produto_os_v1.sql nada é gravado e o relatório calcula
 * só pelo percentual do vendedor/técnico.
 */

if (!function_exists('os_commission_columns')) {
    function os_commission_columns(PDO $pdo): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $has = static function (string $table, string $col) use ($pdo): bool {
            try {
                $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
                $st->execute([$table, $col]);
                return (int)$st->fetchColumn() > 0;
            } catch (Throwable $e) {
                return false;
            }
        };
        $cache = [
            'product' => $has('produtos', 'commission_percent'),
            'items' => $has('os_order_items', 'commission_at'),
            'seller' => $has('finance_people', 'seller_commission_percent'),
            'batch' => $has('os_orders', 'batch_invoice_id') && $has('os_batch_invoices', 'pedido_id'),
        ];
        return $cache;
    }
}

if (!function_exists('os_commission_pct_or_null')) {
    function os_commission_pct_or_null($v): ?float
    {
        if ($v === null || $v === '' || $v === false) return null;
        return max(0.0, min(100.0, round((float)$v, 2)));
    }
}

if (!function_exists('os_commission_compute')) {
    /**
     * Calcula a comissão de todos os itens das O.S. informadas (com os percentuais ATUAIS).
     * Retorna [item_id => ['order_id','item_id','person_id','line_total','discount','base','percent','amount','source']].
     */
    function os_commission_compute(PDO $pdo, int $companyId, array $osIds): array
    {
        $osIds = array_values(array_unique(array_filter(array_map('intval', $osIds), static fn($v) => $v > 0)));
        if ($companyId <= 0 || !$osIds) return [];
        $cols = os_commission_columns($pdo);
        $out = [];
        foreach (array_chunk($osIds, 300) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare("SELECT id, discount_amount FROM os_orders WHERE company_id=? AND id IN ($ph)");
            $st->execute(array_merge([$companyId], $chunk));
            $discounts = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $o) $discounts[(int)$o['id']] = max(0.0, (float)$o['discount_amount']);

            $prodCol = $cols['product'] ? 'p.commission_percent' : 'NULL';
            $st = $pdo->prepare("SELECT oi.id, oi.order_id, oi.produto_id, oi.quantity, oi.unit_price, oi.seller_person_id, oi.technician_person_id, $prodCol AS product_pct
                FROM os_order_items oi LEFT JOIN produtos p ON p.company_id=oi.company_id AND p.id=oi.produto_id
                WHERE oi.company_id=? AND oi.order_id IN ($ph) ORDER BY oi.order_id, oi.id");
            $st->execute(array_merge([$companyId], $chunk));
            $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $personIds = [];
            foreach ($items as $it) {
                $pid = (int)($it['seller_person_id'] ?? 0) ?: (int)($it['technician_person_id'] ?? 0);
                if ($pid > 0) $personIds[$pid] = true;
            }
            $personPct = [];
            if ($personIds && $cols['seller']) {
                $ids = array_keys($personIds);
                $ph2 = implode(',', array_fill(0, count($ids), '?'));
                $sp = $pdo->prepare("SELECT id, seller_commission_percent FROM finance_people WHERE company_id=? AND id IN ($ph2)");
                $sp->execute(array_merge([$companyId], $ids));
                foreach ($sp->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) $personPct[(int)$p['id']] = os_commission_pct_or_null($p['seller_commission_percent']);
            }

            // Mesmo critério do faturamento: só itens válidos, total da linha = qtd x unitário (2 casas).
            $byOrder = [];
            foreach ($items as $it) {
                $qty = round((float)$it['quantity'], 4);
                $price = round((float)$it['unit_price'], 6);
                if ((int)$it['produto_id'] <= 0 || $qty <= 0 || $price < 0) continue;
                $it['_line'] = round($qty * $price, 2);
                $byOrder[(int)$it['order_id']][] = $it;
            }
            foreach ($byOrder as $orderId => $rows) {
                $gross = 0.0;
                foreach ($rows as $r) $gross += $r['_line'];
                $gross = round($gross, 2);
                $disc = min($gross, round($discounts[$orderId] ?? 0.0, 2));
                // Rateio do desconto geral proporcional ao valor; a sobra de centavos vai para o maior item.
                $shares = [];
                $given = 0.0;
                $biggest = null;
                foreach ($rows as $k => $r) {
                    $shares[$k] = $gross > 0 ? round($disc * $r['_line'] / $gross, 2) : 0.0;
                    $given += $shares[$k];
                    if ($biggest === null || $r['_line'] > $rows[$biggest]['_line']) $biggest = $k;
                }
                if ($biggest !== null) $shares[$biggest] = round($shares[$biggest] + round($disc - $given, 2), 2);
                foreach ($rows as $k => $r) {
                    $pid = (int)($r['seller_person_id'] ?? 0) ?: (int)($r['technician_person_id'] ?? 0);
                    $base = max(0.0, round($r['_line'] - $shares[$k], 2));
                    $pct = null;
                    $source = '';
                    if ($pid > 0) {
                        $prodPct = os_commission_pct_or_null($r['product_pct']);
                        if ($prodPct !== null) { $pct = $prodPct; $source = 'PRODUTO'; }
                        elseif (($personPct[$pid] ?? null) !== null) { $pct = $personPct[$pid]; $source = 'VENDEDOR'; }
                    }
                    $out[(int)$r['id']] = [
                        'order_id' => (int)$orderId,
                        'item_id' => (int)$r['id'],
                        'person_id' => $pid,
                        'line_total' => $r['_line'],
                        'discount' => $shares[$k],
                        'base' => $base,
                        'percent' => $pct,
                        'amount' => $pct === null ? 0.0 : round($base * $pct / 100, 2),
                        'source' => $source,
                    ];
                }
            }
        }
        return $out;
    }
}

if (!function_exists('os_commission_freeze')) {
    /**
     * Grava a comissão de cada item das O.S. (chamar no faturamento, dentro da mesma transação).
     * Nunca impede o faturamento: sem a migração não faz nada; erro só vai para o log.
     */
    function os_commission_freeze(PDO $pdo, int $companyId, array $osIds): void
    {
        try {
            if (!os_commission_columns($pdo)['items']) return;
            $calc = os_commission_compute($pdo, $companyId, $osIds);
            if (!$calc) return;
            $up = $pdo->prepare('UPDATE os_order_items SET commission_percent=?, commission_base=?, commission_amount=?, commission_source=?, commission_at=NOW() WHERE company_id=? AND id=?');
            foreach ($calc as $c) {
                $up->execute([$c['percent'], $c['base'], $c['amount'], $c['source'] !== '' ? $c['source'] : null, $companyId, $c['item_id']]);
            }
        } catch (Throwable $e) {
            error_log('[nexa][os_commission_freeze] empresa ' . $companyId . ': ' . $e->getMessage());
        }
    }
}

if (!function_exists('os_commission_report_items')) {
    /**
     * Itens de O.S. FATURADAS no período (data do faturamento), com o Vendedor/Técnico e a comissão.
     * $itemType: '' (todos), 'PRODUTO' ou 'SERVICO'. $personId > 0 filtra o responsável.
     * Retorna ['rows'=>[...], 'without_responsible'=>n].
     */
    function os_commission_report_items(PDO $pdo, int $companyId, string $from, string $to, int $personId = 0, string $itemType = ''): array
    {
        $cols = os_commission_columns($pdo);
        $snap = $cols['items'] ? ', oi.commission_percent, oi.commission_base, oi.commission_amount, oi.commission_source, oi.commission_at' : '';
        // Pedido gerado no faturamento: o da própria O.S. ou, na fatura de várias O.S., o da fatura.
        $snap .= $cols['batch'] ? ', COALESCE(NULLIF(o.pedido_id,0), bi.pedido_id) AS billed_pedido_id' : ', o.pedido_id AS billed_pedido_id';
        $batchJoin = $cols['batch'] ? ' LEFT JOIN os_batch_invoices bi ON bi.company_id=o.company_id AND bi.id=o.batch_invoice_id' : '';
        $where = ["o.company_id=?", "o.billing_status='FATURADA'", "o.billed_at IS NOT NULL", "DATE(o.billed_at) BETWEEN ? AND ?", "oi.produto_id>0", "oi.quantity>0"];
        $params = [$companyId, $from, $to];
        if ($itemType === 'PRODUTO') $where[] = "UPPER(oi.item_type)='PRODUTO'";
        elseif ($itemType === 'SERVICO') $where[] = "UPPER(oi.item_type)<>'PRODUTO'";
        $sql = "SELECT oi.id, oi.order_id, oi.item_type, oi.description_snapshot, oi.quantity, oi.unit_price,
                       oi.seller_person_id, oi.seller_name_snapshot, oi.technician_person_id, oi.technician_name_snapshot,
                       o.os_number, o.billed_at, o.person_name_snapshot, o.total_general AS os_total, fp.name AS customer_name $snap
                FROM os_order_items oi
                INNER JOIN os_orders o ON o.company_id=oi.company_id AND o.id=oi.order_id
                LEFT JOIN finance_people fp ON fp.company_id=o.company_id AND fp.id=o.person_id$batchJoin
                WHERE " . implode(' AND ', $where) . " ORDER BY o.billed_at, o.os_number, oi.id";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // O.S. sem comissão gravada (faturadas antes da migração): calcula na hora.
        $live = [];
        foreach ($items as $it) if (empty($it['commission_at'])) $live[(int)$it['order_id']] = true;
        $calc = $live ? os_commission_compute($pdo, $companyId, array_keys($live)) : [];

        $rows = [];
        $without = 0;
        foreach ($items as $it) {
            $pid = (int)($it['seller_person_id'] ?? 0) ?: (int)($it['technician_person_id'] ?? 0);
            if ($pid <= 0) { $without++; continue; }
            if ($personId > 0 && $pid !== $personId) continue;
            $line = round(round((float)$it['quantity'], 4) * round((float)$it['unit_price'], 6), 2);
            if (!empty($it['commission_at'])) {
                $base = (float)$it['commission_base'];
                $pct = os_commission_pct_or_null($it['commission_percent']);
                $amount = (float)$it['commission_amount'];
                $source = (string)($it['commission_source'] ?? '');
                $frozen = true;
            } else {
                $c = $calc[(int)$it['id']] ?? null;
                $base = $c ? $c['base'] : $line;
                $pct = $c ? $c['percent'] : null;
                $amount = $c ? $c['amount'] : 0.0;
                $source = $c ? $c['source'] : '';
                $frozen = false;
            }
            $name = trim((string)($it['seller_name_snapshot'] ?? '')) ?: trim((string)($it['technician_name_snapshot'] ?? ''));
            $rows[] = [
                'item_id' => (int)$it['id'],
                'order_id' => (int)$it['order_id'],
                'os_number' => (int)$it['os_number'],
                'os_total' => (float)($it['os_total'] ?? 0),
                'pedido_id' => (int)($it['billed_pedido_id'] ?? 0),
                'unit_price' => (float)$it['unit_price'],
                'billed_at' => (string)$it['billed_at'],
                'customer' => trim((string)($it['customer_name'] ?? '')) ?: trim((string)($it['person_name_snapshot'] ?? '')),
                'person_id' => $pid,
                'person_name' => $name,
                'item_type' => strtoupper((string)$it['item_type']) === 'PRODUTO' ? 'PRODUTO' : 'SERVICO',
                'description' => (string)$it['description_snapshot'],
                'quantity' => (float)$it['quantity'],
                'line_total' => $line,
                'discount' => max(0.0, round($line - $base, 2)),
                'base' => $base,
                'percent' => $pct,
                'amount' => $amount,
                'source' => $source,
                'frozen' => $frozen,
            ];
        }
        // Nome atual do cadastro (o gravado no item fica só de reserva).
        $missing = [];
        foreach ($rows as $r) $missing[$r['person_id']] = true;
        if ($missing) {
            $ids = array_keys($missing);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $sp = $pdo->prepare("SELECT id, name FROM finance_people WHERE company_id=? AND id IN ($ph)");
            $sp->execute(array_merge([$companyId], $ids));
            $map = [];
            foreach ($sp->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) $map[(int)$p['id']] = (string)$p['name'];
            foreach ($rows as &$r) {
                $current = trim($map[$r['person_id']] ?? '');
                if ($current !== '') $r['person_name'] = $current;
                elseif ($r['person_name'] === '') $r['person_name'] = 'Pessoa #' . $r['person_id'];
            }
            unset($r);
        }
        return ['rows' => $rows, 'without_responsible' => $without];
    }
}
