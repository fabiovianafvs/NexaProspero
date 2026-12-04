<?php
declare(strict_types=1);

// Pessoas - Etiquetas (db/20261204_pessoas_etiquetas_v1.sql, tabela finance_people_tags):
// etiquetas livres por pessoa ("VIP", "Revenda", "Inadimplente"...), gravadas na aba Etiquetas
// do cadastro e usadas no público das Campanhas do WhatsApp. Sem a migração tudo devolve vazio.
// tag_key = etiqueta sem acento, em minúsculas e com espaços simples: "Café VIP" e "cafe  vip"
// são a mesma etiqueta (é como o banco compara, utf8mb4_unicode_ci).

if (!function_exists('person_tags_ready')) {
  function person_tags_ready(PDO $pdo): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
      $st = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'finance_people_tags'");
      $ok = $st && (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) {
      $ok = false;
    }
    return $ok;
  }
}

if (!function_exists('person_tags_max')) {
  /** Quantas etiquetas uma pessoa pode ter. */
  function person_tags_max(): int { return 20; }
}

if (!function_exists('person_tags_clean')) {
  /** Texto da etiqueta como será mostrado: sem vírgula/ponto e vírgula, espaços simples, até 30 caracteres. */
  function person_tags_clean($tag): string {
    $t = preg_replace('/[\x00-\x1F\x7F,;]+/u', ' ', (string)$tag) ?? '';
    $t = trim(preg_replace('/\s+/u', ' ', $t) ?? '');
    return trim(mb_substr($t, 0, 30, 'UTF-8'));
  }
}

if (!function_exists('person_tags_key')) {
  /** Chave de comparação: sem acento, minúsculas, espaços simples. */
  function person_tags_key($tag): string {
    $t = mb_strtolower(person_tags_clean($tag), 'UTF-8');
    $t = strtr($t, [
      'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
      'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
      'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
    ]);
    return mb_substr($t, 0, 30, 'UTF-8');
  }
}

if (!function_exists('person_tags_list')) {
  /** Lista (array ou texto separado por vírgula) → etiquetas limpas, sem repetir, até o máximo. */
  function person_tags_list($tags, ?int $max = null): array {
    $parts = is_array($tags) ? $tags : preg_split('/[,;]+/', (string)$tags);
    $max = $max ?? person_tags_max();
    $out = [];
    foreach ((array)$parts as $p) {
      $t = person_tags_clean($p);
      $k = person_tags_key($t);
      if ($t === '' || $k === '' || isset($out[$k])) continue;
      $out[$k] = $t;
      if (count($out) >= $max) break;
    }
    return array_values($out);
  }
}

if (!function_exists('person_tags_get')) {
  /** Etiquetas de uma pessoa, em ordem alfabética. */
  function person_tags_get(PDO $pdo, int $companyId, int $personId): array {
    if ($personId <= 0 || !person_tags_ready($pdo)) return [];
    $st = $pdo->prepare('SELECT tag FROM finance_people_tags WHERE company_id = ? AND person_id = ? ORDER BY tag_key');
    $st->execute([$companyId, $personId]);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
  }
}

if (!function_exists('person_tags_set')) {
  /**
   * Grava as etiquetas da pessoa (substitui as anteriores). A pessoa tem de ser da empresa.
   * Devolve a lista gravada.
   */
  function person_tags_set(PDO $pdo, int $companyId, int $personId, $tags, ?int $userId = null): array {
    if (!person_tags_ready($pdo)) throw new RuntimeException('As etiquetas ainda não estão disponíveis: aplique a migração "Pessoas - Etiquetas v1" no Atualizador do Banco.');
    $st = $pdo->prepare('SELECT id FROM finance_people WHERE company_id = ? AND id = ? LIMIT 1');
    $st->execute([$companyId, $personId]);
    if (!$st->fetchColumn()) throw new RuntimeException('Pessoa não encontrada.');
    $raw = is_array($tags) ? $tags : (preg_split('/[,;]+/', (string)$tags) ?: []);
    $wanted = person_tags_list($raw, 1000);
    if (count($wanted) > person_tags_max()) throw new RuntimeException('Cada pessoa pode ter no máximo ' . person_tags_max() . ' etiquetas.');
    $byKey = [];
    foreach ($wanted as $t) $byKey[person_tags_key($t)] = $t;

    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
      $cur = $pdo->prepare('SELECT id, tag, tag_key FROM finance_people_tags WHERE company_id = ? AND person_id = ? FOR UPDATE');
      $cur->execute([$companyId, $personId]);
      $have = [];
      foreach ($cur->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $have[(string)$r['tag_key']] = $r;
      $del = $pdo->prepare('DELETE FROM finance_people_tags WHERE company_id = ? AND id = ?');
      $ins = $pdo->prepare('INSERT INTO finance_people_tags (company_id, person_id, tag, tag_key, created_by, created_at) VALUES (?,?,?,?,?,?)');
      foreach ($have as $k => $r) {
        // Saiu, ou mudou só a grafia ("cafe" → "Café"): apaga e grava de novo (o banco considera
        // os dois textos iguais e um UPDATE poderia não trocar).
        if (!isset($byKey[$k]) || (string)$r['tag'] !== $byKey[$k]) { $del->execute([$companyId, (int)$r['id']]); unset($have[$k]); }
      }
      $now = date('Y-m-d H:i:s');
      foreach ($byKey as $k => $t) {
        if (!isset($have[$k])) $ins->execute([$companyId, $personId, $t, $k, $userId ?: null, $now]);
      }
      if ($own) $pdo->commit();
    } catch (Throwable $e) {
      if ($own && $pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
    return person_tags_get($pdo, $companyId, $personId);
  }
}

if (!function_exists('person_tags_all')) {
  /**
   * Todas as etiquetas da empresa: [tag_key => ['tag' => texto, 'count' => pessoas ativas]],
   * em ordem alfabética. Pessoas inativas não contam.
   */
  function person_tags_all(PDO $pdo, int $companyId): array {
    if (!person_tags_ready($pdo)) return [];
    $st = $pdo->prepare('SELECT t.tag_key, MIN(t.tag) AS tag, COUNT(DISTINCT CASE WHEN p.active = 1 THEN t.person_id END) AS cnt
      FROM finance_people_tags t
      LEFT JOIN finance_people p ON p.company_id = t.company_id AND p.id = t.person_id
      WHERE t.company_id = ?
      GROUP BY t.tag_key
      ORDER BY t.tag_key
      LIMIT 1000');
    $st->execute([$companyId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(string)$r['tag_key']] = ['tag' => (string)$r['tag'], 'count' => (int)$r['cnt']];
    return $out;
  }
}

if (!function_exists('person_tags_map')) {
  /** Etiquetas de várias pessoas: [person_id => [tag, ...]]. */
  function person_tags_map(PDO $pdo, int $companyId, array $personIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $personIds), static fn($i) => $i > 0)));
    if (!$ids || !person_tags_ready($pdo)) return [];
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
      $st = $pdo->prepare('SELECT person_id, tag FROM finance_people_tags WHERE company_id = ? AND person_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY tag_key');
      $st->execute(array_merge([$companyId], $chunk));
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int)$r['person_id']][] = (string)$r['tag'];
    }
    return $out;
  }
}

if (!function_exists('person_tags_keys_by_person')) {
  /** [person_id => [tag_key => true]] de todas as pessoas da empresa que têm alguma das chaves. */
  function person_tags_keys_by_person(PDO $pdo, int $companyId, array $keys): array {
    $keys = array_values(array_unique(array_filter(array_map('person_tags_key', $keys), static fn($k) => $k !== '')));
    if (!$keys || !person_tags_ready($pdo)) return [];
    $st = $pdo->prepare('SELECT person_id, tag_key FROM finance_people_tags WHERE company_id = ? AND tag_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
    $st->execute(array_merge([$companyId], $keys));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int)$r['person_id']][person_tags_key((string)$r['tag_key'])] = true;
    return $out;
  }
}

if (!function_exists('person_tags_color')) {
  /** Mesmas cores do assets/tag-input.js (pela etiqueta, sem diferenciar maiúsculas). */
  function person_tags_color(string $tag): array {
    $pal = [['#dcfce7', '#166534'], ['#dbeafe', '#1e40af'], ['#fef3c7', '#92400e'], ['#fce7f3', '#9d174d'], ['#ede9fe', '#5b21b6'], ['#ffedd5', '#9a3412'], ['#ccfbf1', '#115e59'], ['#fee2e2', '#991b1b']];
    $h = 0;
    $s = mb_strtolower(trim($tag), 'UTF-8');
    $len = mb_strlen($s, 'UTF-8');
    for ($i = 0; $i < $len; $i++) {
      $h = ($h * 31 + (int)mb_ord(mb_substr($s, $i, 1, 'UTF-8'), 'UTF-8')) % 4294967296;
    }
    return $pal[$h % count($pal)];
  }
}

if (!function_exists('person_tags_chip')) {
  function person_tags_chip(string $tag): string {
    [$bg, $fg] = person_tags_color($tag);
    return '<span class="nexa-tag" style="display:inline-block;padding:1px 8px;border-radius:999px;font-size:11px;font-weight:800;line-height:1.6;white-space:nowrap;margin:1px 2px 1px 0;background:' . $bg . ';color:' . $fg . '">' . htmlspecialchars($tag, ENT_QUOTES, 'UTF-8') . '</span>';
  }
}

if (!function_exists('person_tags_html')) {
  function person_tags_html(array $tags): string {
    return implode(' ', array_map('person_tags_chip', $tags));
  }
}
