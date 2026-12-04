<?php
declare(strict_types=1);

/**
 * Checkout reduzido do Catálogo de Pedidos (Configurações gerais > Checkout, business config
 * `checkout.reduced`): a Identificação pede só telefone (WhatsApp), nome e data de nascimento.
 *
 * Ao digitar o telefone a tela busca o cadastro (`checkout_reduced_lookup_phone`: só o nome e se
 * já há data de nascimento — a data não sai). No servidor o cliente é achado pelo TELEFONE + PRIMEIRO
 * NOME; sem cadastro, o cliente novo é cadastrado em Pessoas sem documento (aviso da LGPD na tela).
 * Telefone comparado como DDD + 8 últimos dígitos (com ou sem 55 e o 9º dígito), como na
 * importação de clientes.
 */

if (!function_exists('checkout_reduced_phone_key')) {
  function checkout_reduced_phone_key(string $value): string {
    $d = preg_replace('/\D+/', '', $value) ?? '';
    if ((strlen($d) === 12 || strlen($d) === 13) && strncmp($d, '55', 2) === 0) $d = substr($d, 2);
    $d = ltrim($d, '0');
    if (strlen($d) < 10 || strlen($d) > 11) return '';
    return substr($d, 0, 2) . substr($d, -8);
  }
}

if (!function_exists('checkout_reduced_first_name')) {
  function checkout_reduced_first_name(string $name): string {
    $s = function_exists('mb_strtolower') ? mb_strtolower(trim($name), 'UTF-8') : strtolower(trim($name));
    $s = strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n']);
    $parts = preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return (string)($parts[0] ?? '');
  }
}

if (!function_exists('checkout_reduced_find_customer')) {
  /** Cliente ativo com o mesmo telefone e o mesmo primeiro nome: id; 0 = nenhum; -1 = mais de um (não liga). */
  function checkout_reduced_find_customer(PDO $pdo, int $companyId, string $phone, string $name): int {
    $key = checkout_reduced_phone_key($phone);
    $first = checkout_reduced_first_name($name);
    if ($key === '' || $first === '') return 0;
    $like = '%' . substr($key, -8);
    $st = $pdo->prepare('SELECT id, name, phone, whatsapp FROM finance_people WHERE company_id=? AND active=1 AND is_customer=1 AND (whatsapp LIKE ? OR phone LIKE ?) LIMIT 50');
    $st->execute([$companyId, $like, $like]);
    $found = [];
    foreach (($st->fetchAll(PDO::FETCH_ASSOC) ?: []) as $r) {
      if (checkout_reduced_first_name((string)$r['name']) !== $first) continue;
      foreach ([(string)($r['whatsapp'] ?? ''), (string)($r['phone'] ?? '')] as $tel) {
        if (checkout_reduced_phone_key($tel) === $key) { $found[(int)$r['id']] = true; break; }
      }
    }
    if (!$found) return 0;
    return count($found) === 1 ? (int)array_key_first($found) : -1;
  }
}

if (!function_exists('checkout_reduced_link_customer')) {
  /** Cliente achado: completa só o que estiver vazio (data de nascimento, WhatsApp). Nunca troca o nome. */
  function checkout_reduced_link_customer(PDO $pdo, int $companyId, int $personId, string $phone, string $birth): void {
    $digits = preg_replace('/\D+/', '', $phone) ?: '';
    $pdo->prepare("UPDATE finance_people SET
        birth_opening_date = CASE WHEN birth_opening_date IS NULL OR birth_opening_date < '1000-01-01' THEN ? ELSE birth_opening_date END,
        whatsapp = CASE WHEN whatsapp IS NULL OR whatsapp = '' THEN ? ELSE whatsapp END,
        updated_at = NOW()
      WHERE company_id = ? AND id = ?")
      ->execute([$birth !== '' ? $birth : null, $digits !== '' ? $digits : null, $companyId, $personId]);
  }
}

if (!function_exists('checkout_reduced_company_place')) {
  /** Cidade, UF e código IBGE da empresa (Configurações fiscais). Vazio quando não configurado. */
  function checkout_reduced_company_place(PDO $pdo, int $companyId): array {
    $out = ['city' => '', 'uf' => '', 'ibge' => ''];
    try {
      $st = $pdo->prepare('SELECT company_city, uf, city_ibge FROM fiscal_company_config WHERE company_id=? LIMIT 1');
      $st->execute([$companyId]);
      $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
      $out['city'] = trim((string)($r['company_city'] ?? ''));
      $out['uf'] = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string)($r['uf'] ?? '')) ?: '', 0, 2));
      $ibge = preg_replace('/\D+/', '', (string)($r['city_ibge'] ?? '')) ?: '';
      $out['ibge'] = strlen($ibge) === 7 ? $ibge : '';
    } catch (Throwable $e) {}
    return $out;
  }
}

if (!function_exists('checkout_reduced_create_customer')) {
  /** Cadastra o cliente sem CPF/CNPJ (só com o aceite da LGPD). Devolve o id da pessoa. */
  function checkout_reduced_create_customer(PDO $pdo, int $companyId, string $name, string $phone, string $birth): int {
    $digits = preg_replace('/\D+/', '', $phone) ?: '';
    $place = checkout_reduced_company_place($pdo, $companyId);
    $cols = ['company_id']; $params = [$companyId];
    if (function_exists('company_sequence_has_column') && company_sequence_has_column($pdo, 'pessoas')) {
      $cols[] = 'numero_cadastro';
      $params[] = company_sequence_next($pdo, $companyId, 'pessoas');
    }
    foreach ([
      'name' => trim($name) !== '' ? trim($name) : 'Consumidor final',
      'person_type' => 'FISICA',
      'birth_opening_date' => $birth !== '' ? $birth : null,
      'phone' => $digits !== '' ? $digits : null,
      'whatsapp' => $digits !== '' ? $digits : null,
      // Cliente novo do checkout reduzido fica com a cidade/UF/IBGE da própria empresa.
      'city' => $place['city'] !== '' ? $place['city'] : null,
      'state' => $place['uf'] !== '' ? $place['uf'] : null,
      'city_ibge' => $place['ibge'] !== '' ? $place['ibge'] : null,
      'is_customer' => 1,
      'active' => 1,
    ] as $col => $value) { $cols[] = $col; $params[] = $value; }
    $pdo->prepare('INSERT INTO finance_people (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute($params);
    return (int)$pdo->lastInsertId();
  }
}

if (!function_exists('checkout_reduced_lookup_phone')) {
  /**
   * Busca do checkout reduzido ao digitar o telefone: só o NOME e se a data de nascimento já está
   * no cadastro (a data em si, CPF e endereço nunca saem). Acha só quando há UM cliente ativo com
   * esse telefone; mais de um = como se não houvesse (o cliente digita nome e nascimento).
   */
  function checkout_reduced_lookup_phone(PDO $pdo, int $companyId, string $phone): array {
    $key = checkout_reduced_phone_key($phone);
    if ($key === '') return ['ok' => false, 'found' => false];
    $like = '%' . substr($key, -8);
    $st = $pdo->prepare('SELECT id, name, phone, whatsapp, birth_opening_date FROM finance_people WHERE company_id=? AND active=1 AND is_customer=1 AND (whatsapp LIKE ? OR phone LIKE ?) ORDER BY id DESC LIMIT 50');
    $st->execute([$companyId, $like, $like]);
    $hits = [];
    foreach (($st->fetchAll(PDO::FETCH_ASSOC) ?: []) as $r) {
      foreach ([(string)($r['whatsapp'] ?? ''), (string)($r['phone'] ?? '')] as $tel) {
        if (checkout_reduced_phone_key($tel) === $key) { $hits[(int)$r['id']] = $r; break; }
      }
    }
    if (count($hits) !== 1) return ['ok' => true, 'found' => false];
    $r = reset($hits);
    $birth = (string)($r['birth_opening_date'] ?? '');
    return ['ok' => true, 'found' => true, 'name' => trim((string)$r['name']), 'has_birth' => $birth !== '' && $birth >= '1000-01-01'];
  }
}

if (!function_exists('checkout_reduced_rate_ok')) {
  /** Limite de buscas por telefone por sessão do navegador (20 a cada 10 minutos). */
  function checkout_reduced_rate_ok(): bool {
    $now = time();
    $list = array_values(array_filter((array)($_SESSION['nexa_ck_reduced_lookups'] ?? []), static fn($t) => (int)$t > $now - 600));
    if (count($list) >= 20) { $_SESSION['nexa_ck_reduced_lookups'] = $list; return false; }
    $list[] = $now;
    $_SESSION['nexa_ck_reduced_lookups'] = $list;
    return true;
  }
}

if (!function_exists('checkout_reduced_person_birth')) {
  function checkout_reduced_person_birth(PDO $pdo, int $companyId, int $personId): string {
    if ($personId <= 0) return '';
    $st = $pdo->prepare('SELECT birth_opening_date FROM finance_people WHERE company_id=? AND id=? LIMIT 1');
    $st->execute([$companyId, $personId]);
    $b = (string)($st->fetchColumn() ?: '');
    return ($b !== '' && $b >= '1000-01-01') ? substr($b, 0, 10) : '';
  }
}
