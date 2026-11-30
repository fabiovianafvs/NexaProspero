<?php
declare(strict_types=1);

/**
 * Recibo de pagamento do Contas a Pagar (meia folha A4, para o favorecido assinar).
 *
 * Montado a partir das baixas (finance_settlements origin_type PAGAR, só ATIVAS) — um recibo
 * por favorecido: numa baixa em lote de vários fornecedores sai um recibo para cada um.
 * Somente leitura: não grava nada. Toda consulta filtra por company_id.
 */

if (!function_exists('fpr_h')) {
  function fpr_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('fpr_money')) {
  function fpr_money($v): string { return number_format((float)$v, 2, ',', '.'); }
}

if (!function_exists('fpr_column_exists')) {
  function fpr_column_exists(PDO $pdo, string $table, string $column): bool {
    static $memo = [];
    $k = $table . '.' . $column;
    if (isset($memo[$k])) return $memo[$k];
    if (!preg_match('/^[a-z0-9_]+$/i', $table . $column)) return $memo[$k] = false;
    try { $pdo->query('SELECT `' . $column . '` FROM `' . $table . '` LIMIT 0'); return $memo[$k] = true; } catch (Throwable $e) { return $memo[$k] = false; }
  }
}

if (!function_exists('fpr_ids_from_string')) {
  /** "12,13,14" → [12,13,14] (no máximo 200). */
  function fpr_ids_from_string(string $raw): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[^0-9]+/', $raw) ?: []), static fn($i) => $i > 0)));
    return array_slice($ids, 0, 200);
  }
}

if (!function_exists('fpr_settlements_after')) {
  /** Baixas criadas depois de $afterId para os títulos informados (usado logo após baixar). */
  function fpr_settlements_after(PDO $pdo, int $companyId, int $afterId, array $originIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $originIds), static fn($i) => $i > 0)));
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id FROM finance_settlements WHERE company_id=? AND id>? AND origin_type='PAGAR' AND origin_id IN ({$ph}) ORDER BY id");
    $st->execute(array_merge([$companyId, $afterId], $ids));
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
  }
}

if (!function_exists('fpr_last_settlement_id')) {
  function fpr_last_settlement_id(PDO $pdo, int $companyId): int {
    $st = $pdo->prepare('SELECT COALESCE(MAX(id),0) FROM finance_settlements WHERE company_id=?');
    $st->execute([$companyId]);
    return (int)$st->fetchColumn();
  }
}

if (!function_exists('fpr_company')) {
  /** Quem paga: razão social, CNPJ, endereço e cidade (configuração fiscal → cadastro da empresa). */
  function fpr_company(PDO $pdo, int $companyId): array {
    $pick = static function (array $row, array $keys): string {
      foreach ($keys as $k) { $v = trim((string)($row[$k] ?? '')); if ($v !== '') return $v; }
      return '';
    };
    $company = []; $fiscal = [];
    try { $st = $pdo->prepare('SELECT * FROM companies WHERE id=? LIMIT 1'); $st->execute([$companyId]); $company = $st->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) {}
    try { $st = $pdo->prepare('SELECT * FROM fiscal_company_config WHERE company_id=? LIMIT 1'); $st->execute([$companyId]); $fiscal = $st->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) {}
    $num = $pick($fiscal, ['company_number']) ?: $pick($company, ['numero', 'number']);
    $street = $pick($fiscal, ['company_address']) ?: $pick($company, ['endereco', 'address']);
    $district = $pick($fiscal, ['company_district']) ?: $pick($company, ['bairro', 'district']);
    return [
      'name' => $pick($fiscal, ['company_name']) ?: $pick($company, ['razao_social', 'legal_name', 'name']),
      'trade' => $pick($fiscal, ['company_trade_name']) ?: $pick($company, ['fantasy_name', 'trade_name']),
      'doc' => $pick($fiscal, ['company_cnpj']) ?: $pick($company, ['cnpj', 'cpf', 'document']),
      'address' => trim($street . ($num !== '' ? ', ' . $num : '') . ($district !== '' ? ' - ' . $district : ''), ' ,-'),
      'city' => $pick($fiscal, ['company_city']) ?: $pick($company, ['cidade', 'city']),
      'uf' => $pick($fiscal, ['company_state', 'state', 'uf']) ?: $pick($company, ['estado', 'state', 'uf']),
      'phone' => $pick($company, ['phone', 'telefone', 'whatsapp']),
    ];
  }
}

if (!function_exists('fpr_doc_format')) {
  function fpr_doc_format(string $doc): string {
    $d = preg_replace('/\D+/', '', $doc) ?? '';
    if (strlen($d) === 14) return preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $d) ?? $doc;
    if (strlen($d) === 11) return preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $d) ?? $doc;
    return trim($doc);
  }
}

if (!function_exists('fpr_extenso')) {
  /** Valor em reais por extenso: 1234.56 → "mil duzentos e trinta e quatro reais e cinquenta e seis centavos". */
  function fpr_extenso(float $value): string {
    $value = round(abs($value), 2);
    $reais = (int)floor($value);
    $cent = (int)round(($value - $reais) * 100);
    if ($cent === 100) { $reais++; $cent = 0; }
    $u = ['', 'um', 'dois', 'três', 'quatro', 'cinco', 'seis', 'sete', 'oito', 'nove', 'dez', 'onze', 'doze', 'treze', 'quatorze', 'quinze', 'dezesseis', 'dezessete', 'dezoito', 'dezenove'];
    $d = ['', '', 'vinte', 'trinta', 'quarenta', 'cinquenta', 'sessenta', 'setenta', 'oitenta', 'noventa'];
    $c = ['', 'cento', 'duzentos', 'trezentos', 'quatrocentos', 'quinhentos', 'seiscentos', 'setecentos', 'oitocentos', 'novecentos'];
    $ate999 = static function (int $n) use ($u, $d, $c): string {
      if ($n === 0) return '';
      if ($n === 100) return 'cem';
      $parts = [];
      if ($n >= 100) { $parts[] = $c[intdiv($n, 100)]; $n %= 100; }
      if ($n >= 20) { $parts[] = $d[intdiv($n, 10)]; $n %= 10; if ($n > 0) $parts[] = $u[$n]; }
      elseif ($n > 0) $parts[] = $u[$n];
      return implode(' e ', $parts);
    };
    $inteiro = static function (int $n) use ($ate999): string {
      if ($n === 0) return 'zero';
      $grupos = [];
      $escalas = [['', ''], ['mil', 'mil'], ['milhão', 'milhões'], ['bilhão', 'bilhões']];
      $i = 0;
      while ($n > 0 && $i < count($escalas)) {
        $g = $n % 1000;
        if ($g > 0) {
          $txt = ($i === 1 && $g === 1) ? 'mil' : trim($ate999($g) . ' ' . ($g === 1 ? $escalas[$i][0] : $escalas[$i][1]));
          $grupos[] = ['n' => $g, 't' => $txt];
        }
        $n = intdiv($n, 1000); $i++;
      }
      $grupos = array_reverse($grupos);
      $out = '';
      foreach ($grupos as $k => $g) {
        if ($k === 0) { $out = $g['t']; continue; }
        // "e" antes do último grupo quando ele é menor que 100 ou centena exata
        $last = $k === count($grupos) - 1;
        $out .= ($last && ($g['n'] < 100 || $g['n'] % 100 === 0)) ? ' e ' . $g['t'] : ' ' . $g['t'];
      }
      return $out;
    };
    $txt = '';
    if ($reais > 0) {
      $txt = $inteiro($reais);
      $milhao = $reais >= 1000000 && $reais % 1000000 === 0;
      $txt .= ($reais === 1 ? ' real' : ($milhao ? ' de reais' : ' reais'));
    }
    if ($cent > 0) $txt .= ($txt !== '' ? ' e ' : '') . $inteiro($cent) . ($cent === 1 ? ' centavo' : ' centavos');
    return $txt !== '' ? $txt : 'zero real';
  }
}

if (!function_exists('fpr_date_long')) {
  function fpr_date_long(string $date): string {
    $ts = strtotime($date ?: 'today') ?: time();
    $m = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    return (int)date('j', $ts) . ' de ' . $m[(int)date('n', $ts)] . ' de ' . date('Y', $ts);
  }
}

if (!function_exists('fpr_load')) {
  /**
   * Recibos das baixas informadas, agrupados por favorecido:
   * [{person:{name,doc}, rows:[...], total, payments:{forma=>valor}, date, notes, number}]
   */
  function fpr_load(PDO $pdo, int $companyId, array $settlementIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $settlementIds), static fn($i) => $i > 0)));
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $params = array_merge([$companyId], $ids);
    $statusWhere = fpr_column_exists($pdo, 'finance_settlements', 'status') ? " AND COALESCE(s.status,'ATIVO')='ATIVO'" : '';
    $st = $pdo->prepare("SELECT s.id AS settlement_id, s.settlement_date, s.payment_method, s.amount AS principal_amount,
        COALESCE(s.fine_amount,0) AS fine_amount, COALESCE(s.interest_amount,0) AS interest_amount, COALESCE(s.discount_amount,0) AS discount_amount, s.notes,
        b.name AS bank_name,
        r.id AS title_id, r.person_id, r.description, r.document_number, r.installment, r.due_date,
        p.name AS person_name, p.document AS person_document
      FROM finance_settlements s
      INNER JOIN finance_payables r ON r.company_id=s.company_id AND r.id=s.origin_id
      LEFT JOIN finance_people p ON p.company_id=r.company_id AND p.id=r.person_id
      LEFT JOIN finance_bank_accounts b ON b.company_id=s.company_id AND b.id=s.bank_account_id
      WHERE s.company_id=? AND s.origin_type='PAGAR'{$statusWhere} AND s.id IN ({$ph})
      ORDER BY p.name, s.id");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (!$rows) return [];

    $payMap = [];
    try {
      $stPay = $pdo->prepare("SELECT sp.settlement_id, sp.payment_method, sp.amount
        FROM finance_settlement_payments sp WHERE sp.company_id=? AND sp.settlement_id IN ({$ph}) ORDER BY sp.settlement_id, sp.id");
      $stPay->execute($params);
      foreach ($stPay->fetchAll(PDO::FETCH_ASSOC) ?: [] as $pr) $payMap[(int)$pr['settlement_id']][] = $pr;
    } catch (Throwable $ignored) {}

    $groups = [];
    foreach ($rows as $row) {
      $pid = (int)($row['person_id'] ?? 0);
      $key = $pid > 0 ? 'p' . $pid : 'n' . trim((string)($row['person_name'] ?? ''));
      if (!isset($groups[$key])) {
        $groups[$key] = [
          'person' => ['name' => trim((string)($row['person_name'] ?? '')), 'doc' => fpr_doc_format((string)($row['person_document'] ?? ''))],
          'rows' => [], 'total' => 0.0, 'payments' => [], 'date' => (string)$row['settlement_date'], 'notes' => [], 'number' => 'PAG-' . (int)$row['settlement_id'],
        ];
      }
      $paid = round((float)$row['principal_amount'] + (float)$row['fine_amount'] + (float)$row['interest_amount'] - (float)$row['discount_amount'], 2);
      $row['paid'] = $paid;
      $groups[$key]['rows'][] = $row;
      $groups[$key]['total'] += $paid;
      if ((string)$row['settlement_date'] > $groups[$key]['date']) $groups[$key]['date'] = (string)$row['settlement_date'];
      $note = trim((string)($row['notes'] ?? ''));
      if ($note !== '' && !in_array($note, $groups[$key]['notes'], true)) $groups[$key]['notes'][] = $note;
      $pays = $payMap[(int)$row['settlement_id']] ?? [];
      if ($pays) {
        foreach ($pays as $pay) {
          $name = trim((string)($pay['payment_method'] ?? '')) ?: 'Não informado';
          $groups[$key]['payments'][$name] = ($groups[$key]['payments'][$name] ?? 0.0) + (float)$pay['amount'];
        }
      } else {
        $name = trim((string)($row['payment_method'] ?? '')) ?: 'Não informado';
        $bank = trim((string)($row['bank_name'] ?? ''));
        if ($bank !== '') $name .= ' (' . $bank . ')';
        $groups[$key]['payments'][$name] = ($groups[$key]['payments'][$name] ?? 0.0) + $paid;
      }
    }
    foreach ($groups as &$g) $g['total'] = round($g['total'], 2);
    unset($g);
    return array_values($groups);
  }
}
