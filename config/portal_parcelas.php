<?php
declare(strict_types=1);

/**
 * Nexa Próspero - Link de consulta de parcelas com Pix (Contas a Receber).
 *
 * O cliente da empresa abre /consulta/<empresa>, digita CPF/CNPJ + data de nascimento/abertura (as duas do cadastro
 * de Pessoas), vê as parcelas em aberto com juros/multa/desconto do dia (regras do Contas a Receber), marca as que
 * quer pagar e recebe o QR Code Pix na tela (forma de pagamento "Pix automático": Itaú ou Sicoob).
 * Quando o banco confirma o Pix (a página consulta a cada poucos segundos e o worker de 1 em 1 minuto), o Nexa dá
 * baixa sozinho nas parcelas — tudo ou nada, numa transação, com os valores calculados na hora de gerar o Pix.
 *
 * Tabelas (db/20261203_portal_parcelas_v1.sql): portal_parcelas_tentativas, portal_parcelas_pix, portal_parcelas_pix_itens.
 * Configuração em app_config chave portal_parcelas. Homologação = Pix SIMULADO (nunca chama o banco).
 * Funções pp_*.
 */

require_once __DIR__ . '/config_store.php';
require_once __DIR__ . '/pix_checkout.php';

const PP_CONFIG_KEY = 'portal_parcelas';

if (!function_exists('pp_ready')) {
  function pp_ready(PDO $pdo): bool {
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
      $st = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('portal_parcelas_tentativas','portal_parcelas_pix','portal_parcelas_pix_itens')");
      return $cache = ((int)$st->fetchColumn() === 3);
    } catch (Throwable $e) {
      return $cache = false;
    }
  }
}

if (!function_exists('pp_h')) {
  function pp_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('pp_simulado')) {
  /** Homologação (ou teste): o Pix é simulado e nunca chama o banco. */
  function pp_simulado(): bool {
    if (!empty($GLOBALS['NEXA_PP_FAKE'])) return true;
    if (!function_exists('nexa_is_homologacao') && is_file(__DIR__ . '/ambiente.php')) require_once __DIR__ . '/ambiente.php';
    return function_exists('nexa_is_homologacao') && nexa_is_homologacao();
  }
}

if (!function_exists('pp_config_defaults')) {
  function pp_config_defaults(): array {
    return ['ativo' => 0, 'payment_method_id' => 0, 'validade_min' => 30, 'aviso' => '', 'whatsapp' => '', 'cor' => ''];
  }
}

if (!function_exists('pp_config')) {
  function pp_config(PDO $pdo, int $companyId): array {
    $raw = [];
    try { $raw = config_store_get($pdo, $companyId, PP_CONFIG_KEY) ?: []; } catch (Throwable $e) { $raw = []; }
    $c = array_merge(pp_config_defaults(), $raw);
    $c['ativo'] = !empty($c['ativo']) ? 1 : 0;
    $c['payment_method_id'] = max(0, (int)$c['payment_method_id']);
    $c['validade_min'] = max(5, min(1440, (int)$c['validade_min']));
    $c['aviso'] = mb_substr(trim((string)$c['aviso']), 0, 300, 'UTF-8');
    $c['whatsapp'] = preg_replace('/\D+/', '', (string)$c['whatsapp']) ?? '';
    $c['cor'] = preg_match('/^#[0-9a-fA-F]{6}$/', (string)$c['cor']) ? strtolower((string)$c['cor']) : '';
    return $c;
  }
}

if (!function_exists('pp_config_save')) {
  function pp_config_save(PDO $pdo, int $companyId, array $in): array {
    $c = pp_config($pdo, $companyId);
    $c['ativo'] = !empty($in['ativo']) ? 1 : 0;
    $c['payment_method_id'] = max(0, (int)($in['payment_method_id'] ?? 0));
    $c['validade_min'] = max(5, min(1440, (int)($in['validade_min'] ?? 30)));
    $c['aviso'] = mb_substr(trim((string)($in['aviso'] ?? '')), 0, 300, 'UTF-8');
    $wa = preg_replace('/\D+/', '', (string)($in['whatsapp'] ?? '')) ?? '';
    if ($wa !== '' && (strlen($wa) < 10 || strlen($wa) > 13)) throw new RuntimeException('WhatsApp da empresa inválido: use DDD + número.');
    $c['whatsapp'] = $wa;
    $cor = trim((string)($in['cor'] ?? ''));
    $c['cor'] = preg_match('/^#[0-9a-fA-F]{6}$/', $cor) ? strtolower($cor) : '';
    if ($c['ativo']) {
      if ($c['payment_method_id'] <= 0) throw new RuntimeException('Escolha a forma de pagamento Pix (com "Pix automático") que vai gerar o QR Code.');
      $ok = false;
      foreach (pp_pix_methods($pdo, $companyId) as $m) if ((int)$m['id'] === $c['payment_method_id']) $ok = true;
      if (!$ok) throw new RuntimeException('A forma de pagamento escolhida não é Pix com QR Code automático ou está inativa.');
    }
    config_store_set($pdo, $companyId, PP_CONFIG_KEY, $c);
    return $c;
  }
}

if (!function_exists('pp_pix_methods')) {
  /** Formas de pagamento Pix com "Pix automático" (QR Code dinâmico) da empresa. */
  function pp_pix_methods(PDO $pdo, int $companyId): array {
    try {
      $st = $pdo->prepare("SELECT id, name, pix_provider, pix_key, default_bank_account_id FROM finance_payment_methods WHERE company_id=? AND is_active=1 AND pix_auto_qr_enabled=1 ORDER BY name");
      $st->execute([$companyId]);
      return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
      return [];
    }
  }
}

if (!function_exists('pp_link')) {
  function pp_link(PDO $pdo, int $companyId): string {
    $slug = '';
    try {
      $st = $pdo->prepare('SELECT slug FROM companies WHERE id=? LIMIT 1');
      $st->execute([$companyId]);
      $slug = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {}
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/[^a-z0-9.:-]/', '', $host) ?: 'app.nexaprospero.com.br';
    return 'https://' . $host . '/consulta/' . rawurlencode($slug);
  }
}

/* ---------- documento e data ---------- */

if (!function_exists('pp_digits')) {
  function pp_digits($v): string { return preg_replace('/\D+/', '', (string)$v) ?? ''; }
}

if (!function_exists('pp_cpf_valido')) {
  function pp_cpf_valido(string $c): bool {
    if (strlen($c) !== 11 || preg_match('/^(\d)\1{10}$/', $c)) return false;
    for ($t = 9; $t < 11; $t++) {
      $s = 0;
      for ($i = 0; $i < $t; $i++) $s += (int)$c[$i] * (($t + 1) - $i);
      $d = ((10 * $s) % 11) % 10;
      if ((int)$c[$t] !== $d) return false;
    }
    return true;
  }
}

if (!function_exists('pp_cnpj_valido')) {
  function pp_cnpj_valido(string $c): bool {
    if (strlen($c) !== 14 || preg_match('/^(\d)\1{13}$/', $c)) return false;
    $calc = static function (string $base, array $w): int {
      $s = 0;
      foreach ($w as $i => $p) $s += (int)$base[$i] * $p;
      $r = $s % 11;
      return $r < 2 ? 0 : 11 - $r;
    };
    $d1 = $calc($c, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);
    $d2 = $calc($c, [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);
    return (int)$c[12] === $d1 && (int)$c[13] === $d2;
  }
}

if (!function_exists('pp_data')) {
  /** dd/mm/aaaa, ddmmaaaa ou aaaa-mm-dd → aaaa-mm-dd (ou null). */
  function pp_data(string $v): ?string {
    $v = trim($v);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) { $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3]; }
    else {
      $dg = pp_digits($v);
      if (strlen($dg) !== 8) return null;
      $d = (int)substr($dg, 0, 2); $mo = (int)substr($dg, 2, 2); $y = (int)substr($dg, 4, 4);
    }
    if ($y < 1850 || $y > (int)date('Y') || !checkdate($mo, $d, $y)) return null;
    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
  }
}

/* ---------- consulta ---------- */

if (!function_exists('pp_limite')) {
  /** true = pode tentar. Limites: 8 erros por IP em 15 min, 5 erros por documento em 1 h. */
  function pp_limite(PDO $pdo, int $companyId, string $ip, string $docHash): bool {
    $st = $pdo->prepare('SELECT
        (SELECT COUNT(*) FROM portal_parcelas_tentativas WHERE company_id=? AND ip=? AND ok=0 AND created_at > ?) AS por_ip,
        (SELECT COUNT(*) FROM portal_parcelas_tentativas WHERE company_id=? AND doc_hash=? AND ok=0 AND created_at > ?) AS por_doc');
    $st->execute([$companyId, $ip, date('Y-m-d H:i:s', time() - 900), $companyId, $docHash, date('Y-m-d H:i:s', time() - 3600)]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return (int)($r['por_ip'] ?? 0) < 8 && (int)($r['por_doc'] ?? 0) < 5;
  }
}

if (!function_exists('pp_tentativa')) {
  function pp_tentativa(PDO $pdo, int $companyId, string $ip, string $docHash, bool $ok): void {
    try {
      $pdo->prepare('INSERT INTO portal_parcelas_tentativas (company_id, ip, doc_hash, ok, created_at) VALUES (?,?,?,?,NOW())')
        ->execute([$companyId, substr($ip, 0, 45), $docHash, $ok ? 1 : 0]);
      if (random_int(1, 50) === 1) {
        $pdo->prepare('DELETE FROM portal_parcelas_tentativas WHERE created_at < ? LIMIT 2000')->execute([date('Y-m-d H:i:s', time() - 30 * 86400)]);
      }
    } catch (Throwable $e) {}
  }
}

if (!function_exists('pp_pessoas')) {
  /** Cadastros ativos com este CPF/CNPJ (só números) E esta data de nascimento/abertura. */
  function pp_pessoas(PDO $pdo, int $companyId, string $doc, string $data): array {
    $st = $pdo->prepare("SELECT id, name FROM finance_people
      WHERE company_id = ? AND active = 1 AND birth_opening_date = ?
        AND REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(document,''),'.',''),'-',''),'/',''),' ','') = ?
      ORDER BY id");
    $st->execute([$companyId, $data, $doc]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
}

if (!function_exists('pp_titulos')) {
  /**
   * Parcelas em aberto das pessoas, com o valor do dia (regras de juros/multa/desconto do Contas a Receber).
   * Cada item: id, due_date, descricao, parcela, documento, dias_atraso, principal, multa, juros, desconto, total,
   * pix_pendente (id do Pix aguardando que já contém a parcela, ou 0).
   */
  function pp_titulos(PDO $pdo, int $companyId, array $personIds, ?string $data = null): array {
    $personIds = array_values(array_unique(array_filter(array_map('intval', $personIds))));
    if (!$personIds) return [];
    require_once __DIR__ . '/finance_module.php';
    $data = $data ?: date('Y-m-d');
    $ph = implode(',', array_fill(0, count($personIds), '?'));
    $st = $pdo->prepare("SELECT * FROM finance_receivables WHERE company_id = ? AND person_id IN ($ph)
      AND status IN ('ABERTO','PARCIAL') AND open_amount > 0.009 ORDER BY due_date ASC, id ASC LIMIT 300");
    $st->execute(array_merge([$companyId], $personIds));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $pend = pp_pendentes($pdo, $companyId, array_map(static fn($r) => (int)$r['id'], $rows));
    $out = [];
    foreach ($rows as $r) {
      $adj = finance_cre_adjustments($pdo, $companyId, $r, $data);
      $principal = round((float)$adj['principal_open'], 2);
      if ($principal <= 0.009) continue;
      $fine = round((float)$adj['fine_amount'], 2);
      $interest = round((float)$adj['interest_amount'], 2);
      $discount = round(min((float)$adj['discount_amount'], $principal + $fine + $interest), 2);
      $total = round($principal + $fine + $interest - $discount, 2);
      if ($total <= 0.009) continue;
      $out[] = [
        'id' => (int)$r['id'],
        'due_date' => (string)($r['due_date'] ?? ''),
        'descricao' => trim((string)($r['description'] ?? '')),
        'parcela' => trim((string)($r['installment'] ?? '')),
        'documento' => trim((string)($r['document_number'] ?? '')),
        'dias_atraso' => (int)$adj['late_days'],
        'principal' => $principal,
        'multa' => $fine,
        'juros' => $interest,
        'desconto' => $discount,
        'total' => $total,
        'pix_pendente' => (int)($pend[(int)$r['id']] ?? 0),
      ];
    }
    return $out;
  }
}

if (!function_exists('pp_pendentes')) {
  /** [receivable_id => pix_id] das parcelas que já estão num Pix aguardando pagamento e ainda válido. */
  function pp_pendentes(PDO $pdo, int $companyId, array $receivableIds): array {
    $receivableIds = array_values(array_unique(array_filter(array_map('intval', $receivableIds))));
    if (!$receivableIds) return [];
    $ph = implode(',', array_fill(0, count($receivableIds), '?'));
    $st = $pdo->prepare("SELECT i.receivable_id, p.id FROM portal_parcelas_pix_itens i
      JOIN portal_parcelas_pix p ON p.id = i.pix_id AND p.company_id = i.company_id
      WHERE i.company_id = ? AND i.receivable_id IN ($ph) AND p.status = 'AGUARDANDO' AND (p.expires_at IS NULL OR p.expires_at > ?)");
    $st->execute(array_merge([$companyId], $receivableIds, [date('Y-m-d H:i:s')]));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int)$r['receivable_id']] = (int)$r['id'];
    return $out;
  }
}

/* ---------- Pix ---------- */

if (!function_exists('pp_txid')) {
  function pp_txid(int $companyId): string {
    $raw = 'NXP' . $companyId . date('ymdHis') . strtoupper(bin2hex(random_bytes(8)));
    return substr(preg_replace('/[^A-Za-z0-9]/', '', $raw) ?: strtoupper(bin2hex(random_bytes(16))), 0, 35);
  }
}

if (!function_exists('pp_pix_get')) {
  function pp_pix_get(PDO $pdo, int $companyId, int $pixId): array {
    $st = $pdo->prepare('SELECT * FROM portal_parcelas_pix WHERE company_id=? AND id=? LIMIT 1');
    $st->execute([$companyId, $pixId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
  }
}

if (!function_exists('pp_pix_itens')) {
  function pp_pix_itens(PDO $pdo, int $companyId, int $pixId): array {
    $st = $pdo->prepare('SELECT * FROM portal_parcelas_pix_itens WHERE company_id=? AND pix_id=? ORDER BY due_date, receivable_id');
    $st->execute([$companyId, $pixId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
}

if (!function_exists('pp_pix_publico')) {
  /** O que vai para o navegador do cliente (sem dados internos). */
  function pp_pix_publico(array $p): array {
    $status = strtoupper((string)($p['status'] ?? ''));
    return [
      'id' => (int)($p['id'] ?? 0),
      'status' => $status,
      'pago' => in_array($status, ['BAIXADO', 'CONFERIR'], true),
      'baixado' => $status === 'BAIXADO',
      'expirado' => $status === 'EXPIRADO',
      'valor' => (float)($p['amount'] ?? 0),
      'copia_cola' => in_array($status, ['AGUARDANDO'], true) ? (string)($p['pix_copy_paste'] ?? '') : '',
      'qr' => in_array($status, ['AGUARDANDO'], true) ? (string)($p['qr_image'] ?? '') : '',
      'expira' => !empty($p['expires_at']) ? date('c', strtotime((string)$p['expires_at'])) : '',
      'segundos' => !empty($p['expires_at']) ? max(0, strtotime((string)$p['expires_at']) - time()) : 0,
      'simulado' => strtoupper((string)($p['provider'] ?? '')) === 'SIMULADO',
    ];
  }
}

if (!function_exists('pp_pix_criar')) {
  /**
   * Gera o Pix das parcelas escolhidas. $personIds vem da sessão do cliente (nunca do navegador).
   * Se as mesmas parcelas já têm um Pix aguardando e válido, devolve esse mesmo Pix.
   */
  function pp_pix_criar(PDO $pdo, int $companyId, array $personIds, array $receivableIds, string $sessionKey = ''): array {
    if (!pp_ready($pdo)) throw new RuntimeException('O link de parcelas não está disponível.');
    $cfg = pp_config($pdo, $companyId);
    if (empty($cfg['ativo'])) throw new RuntimeException('O pagamento por Pix não está disponível neste link.');
    $want = array_values(array_unique(array_filter(array_map('intval', $receivableIds))));
    if (!$want) throw new RuntimeException('Marque as parcelas que você quer pagar.');
    if (count($want) > 60) throw new RuntimeException('Escolha no máximo 60 parcelas por Pix.');

    $titulos = [];
    foreach (pp_titulos($pdo, $companyId, $personIds) as $t) $titulos[$t['id']] = $t;
    $sel = [];
    foreach ($want as $id) {
      if (!isset($titulos[$id])) throw new RuntimeException('Uma das parcelas escolhidas não está mais em aberto. Atualize a página.');
      $sel[$id] = $titulos[$id];
    }

    // Parcela já num Pix aguardando: o mesmo conjunto devolve o mesmo Pix; conjunto diferente não pode.
    $pendIds = array_unique(array_filter(array_map(static fn($t) => (int)$t['pix_pendente'], $sel)));
    if ($pendIds) {
      $pend = (int)reset($pendIds);
      $its = array_map(static fn($i) => (int)$i['receivable_id'], pp_pix_itens($pdo, $companyId, $pend));
      sort($its);
      $w = $want;
      sort($w);
      if (count($pendIds) === 1 && $its === $w) {
        $p = pp_pix_get($pdo, $companyId, $pend);
        if ($p) return $p;
      }
      throw new RuntimeException('Uma das parcelas já tem um Pix gerado esperando pagamento. Pague aquele Pix ou espere ele vencer (alguns minutos) para gerar outro.');
    }

    $method = pix_checkout_method_config($pdo, $companyId, (int)$cfg['payment_method_id']);
    if (!$method || empty($method['pix_auto_qr_enabled']) || empty($method['is_active'])) {
      throw new RuntimeException('O pagamento por Pix está indisponível no momento. Fale com a empresa.');
    }
    $method['pix_expiration_seconds'] = (int)$cfg['validade_min'] * 60;
    $amount = round(array_sum(array_map(static fn($t) => (float)$t['total'], $sel)), 2);
    if ($amount < 0.01) throw new RuntimeException('Valor do Pix inválido.');

    $person = 0; $personName = '';
    $stp = $pdo->prepare('SELECT r.person_id, fp.name FROM finance_receivables r LEFT JOIN finance_people fp ON fp.id=r.person_id AND fp.company_id=r.company_id WHERE r.company_id=? AND r.id=? LIMIT 1');
    $stp->execute([$companyId, (int)array_key_first($sel)]);
    if ($pr = $stp->fetch(PDO::FETCH_ASSOC)) { $person = (int)$pr['person_id']; $personName = (string)($pr['name'] ?? ''); }

    $simulado = pp_simulado();
    $provider = $simulado ? 'SIMULADO' : pix_checkout_resolve_provider($pdo, $companyId, $method);
    $txid = pp_txid($companyId);

    $pdo->beginTransaction();
    try {
      $pdo->prepare("INSERT INTO portal_parcelas_pix (company_id, person_id, person_name, payment_method_id, bank_account_id, provider, txid, status, amount, session_key, created_at, updated_at)
        VALUES (?,?,?,?,?,?,?,'CRIANDO',?,?,NOW(),NOW())")
        ->execute([$companyId, $person, mb_substr($personName, 0, 160, 'UTF-8'), (int)$method['id'], (int)($method['default_bank_account_id'] ?? 0) ?: null, $provider, $txid, $amount, $sessionKey !== '' ? hash('sha256', $sessionKey) : null]);
      $pixId = (int)$pdo->lastInsertId();
      $sti = $pdo->prepare('INSERT INTO portal_parcelas_pix_itens (company_id, pix_id, receivable_id, due_date, principal_amount, fine_amount, interest_amount, discount_amount, total_amount) VALUES (?,?,?,?,?,?,?,?,?)');
      foreach ($sel as $t) {
        $sti->execute([$companyId, $pixId, $t['id'], $t['due_date'] ?: null, $t['principal'], $t['multa'], $t['juros'], $t['desconto'], $t['total']]);
      }
      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }

    try {
      $empresa = '';
      try { $st = $pdo->prepare('SELECT name FROM companies WHERE id=?'); $st->execute([$companyId]); $empresa = (string)($st->fetchColumn() ?: ''); } catch (Throwable $e) {}
      $msg = count($sel) . (count($sel) === 1 ? ' parcela' : ' parcelas') . ($empresa !== '' ? ' - ' . $empresa : '');
      if ($simulado) {
        $copy = '00020101021226870014BR.GOV.BCB.PIX2565pix.simulado.nexaprospero/' . $txid . '5204000053039865406' . number_format($amount, 2, '.', '') . '5802BR5913NEXA SIMULADO6009SAO PAULO62070503***6304ABCD';
        $res = ['copy_paste' => $copy, 'qr_image' => pix_checkout_qr_data_uri($copy), 'provider_status' => 'ATIVA',
          'expires_at' => date('Y-m-d H:i:s', time() + (int)$method['pix_expiration_seconds']), 'request_payload' => ['simulado' => true], 'response_payload' => []];
      } else {
        $res = pix_checkout_provider_create($pdo, $companyId, $method, $txid, $amount, $msg);
      }
      $pdo->prepare("UPDATE portal_parcelas_pix SET status='AGUARDANDO', provider_status=?, pix_copy_paste=?, qr_image=?, expires_at=?, request_payload=?, response_payload=?, message=NULL, updated_at=NOW() WHERE company_id=? AND id=?")
        ->execute([(string)($res['provider_status'] ?? ''), (string)($res['copy_paste'] ?? ''), (string)($res['qr_image'] ?? ''), (string)($res['expires_at'] ?? '') ?: null,
          json_encode($res['request_payload'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), json_encode($res['response_payload'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $companyId, $pixId]);
    } catch (Throwable $e) {
      $pdo->prepare("UPDATE portal_parcelas_pix SET status='ERRO', message=?, updated_at=NOW() WHERE company_id=? AND id=?")
        ->execute([mb_substr($e->getMessage(), 0, 500, 'UTF-8'), $companyId, $pixId]);
      error_log('[Link de parcelas] empresa ' . $companyId . ' Pix #' . $pixId . ': ' . $e->getMessage());
      throw new RuntimeException('Não foi possível gerar o Pix agora. Tente de novo em alguns minutos ou fale com a empresa.');
    }
    return pp_pix_get($pdo, $companyId, $pixId);
  }
}

if (!function_exists('pp_pix_conferir')) {
  /**
   * Confere no banco se o Pix foi pago (só Pix AGUARDANDO). Pago = baixa as parcelas (pp_pix_baixar).
   * Vencido sem pagamento = EXPIRADO (com uma última consulta ao banco). $minIntervalo evita consultas seguidas.
   */
  function pp_pix_conferir(PDO $pdo, int $companyId, int $pixId, int $minIntervalo = 4): array {
    $p = pp_pix_get($pdo, $companyId, $pixId);
    if (!$p || strtoupper((string)$p['status']) !== 'AGUARDANDO') return $p;
    if (!empty($p['last_check_at']) && strtotime((string)$p['last_check_at']) > time() - $minIntervalo) return $p;
    // Hora do PHP (a mesma usada nas comparações), não a do MySQL.
    $pdo->prepare('UPDATE portal_parcelas_pix SET last_check_at=? WHERE company_id=? AND id=?')->execute([date('Y-m-d H:i:s'), $companyId, $pixId]);
    $expirou = !empty($p['expires_at']) && strtotime((string)$p['expires_at']) < time() - 60;
    if (strtoupper((string)$p['provider']) === 'SIMULADO') {
      if ($expirou) {
        $pdo->prepare("UPDATE portal_parcelas_pix SET status='EXPIRADO', updated_at=NOW() WHERE company_id=? AND id=? AND status='AGUARDANDO'")->execute([$companyId, $pixId]);
      }
      return pp_pix_get($pdo, $companyId, $pixId);
    }
    try {
      $method = pix_checkout_method_config($pdo, $companyId, (int)$p['payment_method_id']);
      if (!$method) throw new RuntimeException('Forma de pagamento do Pix não encontrada.');
      $r = pix_checkout_provider_status($pdo, $companyId, $method, (string)$p['provider'], (string)$p['txid']);
      $pdo->prepare('UPDATE portal_parcelas_pix SET provider_status=?, response_payload=?, updated_at=NOW() WHERE company_id=? AND id=?')
        ->execute([(string)($r['provider_status'] ?? ''), json_encode($r['response_payload'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $companyId, $pixId]);
      if (!empty($r['paid'])) {
        pp_pix_baixar($pdo, $companyId, $pixId, (string)($r['paid_at'] ?? ''), (float)($r['paid_amount'] ?? 0), (string)($r['e2eid'] ?? ''));
      } elseif ($expirou) {
        $pdo->prepare("UPDATE portal_parcelas_pix SET status='EXPIRADO', updated_at=NOW() WHERE company_id=? AND id=? AND status='AGUARDANDO'")->execute([$companyId, $pixId]);
      }
    } catch (Throwable $e) {
      $pdo->prepare('UPDATE portal_parcelas_pix SET message=?, updated_at=NOW() WHERE company_id=? AND id=?')
        ->execute([mb_substr('Consulta ao banco: ' . $e->getMessage(), 0, 500, 'UTF-8'), $companyId, $pixId]);
    }
    return pp_pix_get($pdo, $companyId, $pixId);
  }
}

if (!function_exists('pp_pix_baixar')) {
  /**
   * Pix pago: baixa todas as parcelas do Pix numa transação, com os valores calculados quando o Pix foi gerado.
   * Se alguma parcela mudou (já baixada, cancelada, saldo menor) ou o valor pago não bate, nada é baixado e o Pix
   * fica CONFERIR (o dinheiro entrou; alguém da empresa confere). Idempotente: Pix já baixado não baixa de novo.
   */
  function pp_pix_baixar(PDO $pdo, int $companyId, int $pixId, string $paidAt = '', float $paidAmount = 0.0, string $e2e = ''): array {
    require_once __DIR__ . '/finance_module.php';
    $ts = $paidAt !== '' ? strtotime($paidAt) : false;
    $paidAtSql = $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');
    $data = substr($paidAtSql, 0, 10);
    $pdo->beginTransaction();
    try {
      $st = $pdo->prepare('SELECT * FROM portal_parcelas_pix WHERE company_id=? AND id=? FOR UPDATE');
      $st->execute([$companyId, $pixId]);
      $p = $st->fetch(PDO::FETCH_ASSOC);
      if (!$p) throw new RuntimeException('Pix não encontrado.');
      if (!in_array(strtoupper((string)$p['status']), ['AGUARDANDO', 'EXPIRADO', 'ERRO'], true)) {
        $pdo->commit();
        return pp_pix_get($pdo, $companyId, $pixId);
      }
      $amount = round((float)$p['amount'], 2);
      if ($paidAmount <= 0) $paidAmount = $amount;
      $pdo->prepare("UPDATE portal_parcelas_pix SET paid_at=?, paid_amount=?, e2eid=COALESCE(NULLIF(?,''),e2eid), updated_at=NOW() WHERE company_id=? AND id=?")
        ->execute([$paidAtSql, round($paidAmount, 2), $e2e, $companyId, $pixId]);

      $itens = pp_pix_itens($pdo, $companyId, $pixId);
      $problema = '';
      if (abs(round($paidAmount, 2) - $amount) > 0.01) $problema = 'Valor pago (R$ ' . number_format($paidAmount, 2, ',', '.') . ') diferente do valor do Pix (R$ ' . number_format($amount, 2, ',', '.') . ').';
      $titulos = [];
      $stt = $pdo->prepare('SELECT * FROM finance_receivables WHERE company_id=? AND id=? FOR UPDATE');
      foreach ($itens as $it) {
        $stt->execute([$companyId, (int)$it['receivable_id']]);
        $t = $stt->fetch(PDO::FETCH_ASSOC);
        if (!$t) { $problema = $problema ?: 'Parcela #' . (int)$it['receivable_id'] . ' não existe mais.'; continue; }
        $stStatus = strtoupper((string)($t['status'] ?? ''));
        $principalOpen = finance_cre_title_principal_open($pdo, $companyId, $t);
        if (!in_array($stStatus, ['ABERTO', 'PARCIAL'], true) || $principalOpen + 0.009 < (float)$it['principal_amount']) {
          $problema = $problema ?: 'A parcela #' . (int)$t['id'] . ' mudou depois que o Pix foi gerado (situação ' . $stStatus . ', saldo R$ ' . number_format($principalOpen, 2, ',', '.') . ').';
        }
        $titulos[(int)$it['id']] = $t;
      }
      if ($problema !== '') {
        $pdo->prepare("UPDATE portal_parcelas_pix SET status='CONFERIR', message=?, updated_at=NOW() WHERE company_id=? AND id=?")
          ->execute([mb_substr('Pix pago, mas as parcelas não foram baixadas: ' . $problema . ' Confira e dê a baixa ou devolva o valor.', 0, 500, 'UTF-8'), $companyId, $pixId]);
        $pdo->commit();
        return pp_pix_get($pdo, $companyId, $pixId);
      }

      $metodo = 'Pix';
      try {
        $stm = $pdo->prepare('SELECT name FROM finance_payment_methods WHERE company_id=? AND id=?');
        $stm->execute([$companyId, (int)$p['payment_method_id']]);
        $metodo = trim((string)($stm->fetchColumn() ?: '')) ?: 'Pix';
      } catch (Throwable $e) {}
      $bankId = (int)($p['bank_account_id'] ?? 0) ?: null;
      $notes = 'Baixa automática pelo link de consulta de parcelas · Pix #' . $pixId . ' · txid ' . $p['txid']
        . ($e2e !== '' ? ' · E2E ' . $e2e : '') . ' · pago em ' . date('d/m/Y H:i', strtotime($paidAtSql)) . ($p['provider'] === 'SIMULADO' ? ' · SIMULADO (homologação)' : '') . '.';
      $ins = $pdo->prepare("INSERT INTO finance_settlements (company_id, origin_type, origin_id, settlement_date, payment_method, bank_account_id, amount, fine_amount, interest_amount, discount_amount, waived_fine_amount, waived_interest_amount, waiver_user_id, notes, movement_id) VALUES (?,'RECEBER',?,?,?,?,?,?,?,?,0,0,NULL,?,NULL)");
      foreach ($itens as $it) {
        $t = $titulos[(int)$it['id']];
        $rid = (int)$t['id'];
        $principal = round((float)$it['principal_amount'], 2);
        $fine = round((float)$it['fine_amount'], 2);
        $interest = round((float)$it['interest_amount'], 2);
        $discount = round((float)$it['discount_amount'], 2);
        $net = round($principal + $fine + $interest - $discount, 2);
        $ins->execute([$companyId, $rid, $data, $metodo, $bankId, $principal, $fine, $interest, $discount, $notes]);
        $settlementId = (int)$pdo->lastInsertId();
        $split = ['payment_method_id' => (int)$p['payment_method_id'] ?: null, 'payment_method' => $metodo, 'bank_account_id' => $bankId, 'amount' => $net];
        $movementId = finance_create_split_movement($pdo, $companyId, 'RECEBER', $rid, $data, $t, $split, $net, '', '', $notes);
        finance_insert_settlement_payment($pdo, $companyId, $settlementId, $split, $net, $movementId ?: null);
        if ($movementId > 0) $pdo->prepare('UPDATE finance_settlements SET movement_id=? WHERE company_id=? AND id=?')->execute([$movementId, $companyId, $settlementId]);
        $pdo->prepare('UPDATE finance_receivables SET paid_amount=paid_amount+?, fine_amount=fine_amount+?, interest_amount=interest_amount+?, discount_amount=discount_amount+?, updated_at=NOW() WHERE company_id=? AND id=?')
          ->execute([$net, $fine, $interest, $discount, $companyId, $rid]);
        finance_update_title_status($pdo, 'finance_receivables', $companyId, $rid);
        $pdo->prepare('UPDATE portal_parcelas_pix_itens SET settlement_id=? WHERE company_id=? AND id=?')->execute([$settlementId, $companyId, (int)$it['id']]);
      }
      $pdo->prepare("UPDATE portal_parcelas_pix SET status='BAIXADO', settled_at=NOW(), message=NULL, updated_at=NOW() WHERE company_id=? AND id=?")->execute([$companyId, $pixId]);
      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      try {
        $pdo->prepare("UPDATE portal_parcelas_pix SET message=?, updated_at=NOW() WHERE company_id=? AND id=?")
          ->execute([mb_substr('Pix pago, erro ao baixar (tenta de novo sozinho): ' . $e->getMessage(), 0, 500, 'UTF-8'), $companyId, $pixId]);
      } catch (Throwable $ignored) {}
      throw $e;
    }
    return pp_pix_get($pdo, $companyId, $pixId);
  }
}

if (!function_exists('pp_dispatch')) {
  /**
   * Worker (a cada minuto): confere no banco os Pix do link que ainda aguardam pagamento — para baixar mesmo se o
   * cliente fechou a página. Pix com mais de 2 dias aguardando não é mais conferido aqui.
   */
  function pp_dispatch(PDO $pdo, int $limite = 60): string {
    if (!pp_ready($pdo)) return 'link de parcelas: sem migração';
    $st = $pdo->prepare("SELECT company_id, id FROM portal_parcelas_pix WHERE status='AGUARDANDO' AND created_at > ? AND (last_check_at IS NULL OR last_check_at < ?) ORDER BY last_check_at IS NULL DESC, last_check_at ASC LIMIT " . max(1, min(500, $limite)));
    $st->execute([date('Y-m-d H:i:s', time() - 2 * 86400), date('Y-m-d H:i:s', time() - 45)]);
    $n = 0; $baixados = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
      $n++;
      try {
        $p = pp_pix_conferir($pdo, (int)$r['company_id'], (int)$r['id'], 30);
        if (in_array(strtoupper((string)($p['status'] ?? '')), ['BAIXADO', 'CONFERIR'], true)) $baixados++;
      } catch (Throwable $e) {
        error_log('[Link de parcelas] conferir Pix #' . (int)$r['id'] . ': ' . $e->getMessage());
      }
    }
    return 'link de parcelas: ' . $n . ' Pix conferido(s), ' . $baixados . ' pago(s)';
  }
}

if (!function_exists('pp_pix_lista')) {
  /** Pix gerados pelo link (tela da empresa). */
  function pp_pix_lista(PDO $pdo, int $companyId, string $status = '', int $limite = 200): array {
    $sql = 'SELECT p.id, p.person_id, p.person_name, p.provider, p.txid, p.status, p.amount, p.expires_at, p.paid_at, p.paid_amount, p.settled_at, p.message, p.created_at,
        (SELECT COUNT(*) FROM portal_parcelas_pix_itens i WHERE i.company_id=p.company_id AND i.pix_id=p.id) AS parcelas
      FROM portal_parcelas_pix p WHERE p.company_id=?';
    $params = [$companyId];
    if ($status !== '' && in_array($status, ['AGUARDANDO', 'BAIXADO', 'CONFERIR', 'EXPIRADO', 'ERRO'], true)) { $sql .= ' AND p.status=?'; $params[] = $status; }
    $sql .= ' ORDER BY p.id DESC LIMIT ' . max(1, min(1000, $limite));
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
}
