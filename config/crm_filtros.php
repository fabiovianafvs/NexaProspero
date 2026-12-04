<?php
declare(strict_types=1);

// CRM > Atendimentos — filtros da lista (sem migração).
// Status, Situação e Responsável aceitam várias escolhas (status_id[], state[],
// responsible_user_id[]; o formato antigo de um valor só continua valendo).
// A última pesquisa fica gravada NO USUÁRIO (app_config, chave por usuário): ao voltar de
// Editar/Tramitar/Novo, ou abrir a tela pelo menu, a lista abre com ela. "Limpar" esquece.

if (!function_exists('crm_filtros_key')) {
  function crm_filtros_key(int $userId): string { return $userId > 0 ? 'ui_crm_filtros_atendimentos_user_' . $userId : ''; }
}

if (!function_exists('crm_filtros_fields')) {
  /** Campos da pesquisa (os que aparecem na URL). */
  function crm_filtros_fields(): array {
    return ['q', 'date_from', 'date_to', 'next_from', 'next_to', 'status_id', 'state', 'responsible_user_id'];
  }
}

if (!function_exists('crm_filtros_empty')) {
  function crm_filtros_empty(): array {
    return ['q' => '', 'date_from' => '', 'date_to' => '', 'next_from' => '', 'next_to' => '', 'status_id' => [], 'state' => [], 'responsible_user_id' => []];
  }
}

if (!function_exists('crm_filtros_ids')) {
  /** Lista de ids (inteiros > 0, sem repetir); aceita um valor só ou uma lista. */
  function crm_filtros_ids($v, int $max = 100): array {
    $out = [];
    foreach ((array)$v as $x) {
      if (is_array($x)) continue;
      $i = (int)$x;
      if ($i > 0) $out[$i] = $i;
      if (count($out) >= $max) break;
    }
    return array_values($out);
  }
}

if (!function_exists('crm_filtros_normalize')) {
  /** Limpa o que veio da URL (ou do que estava gravado). */
  function crm_filtros_normalize(array $in): array {
    $f = crm_filtros_empty();
    $f['q'] = mb_substr(trim((string)(is_array($in['q'] ?? null) ? '' : ($in['q'] ?? ''))), 0, 200, 'UTF-8');
    foreach (['date_from', 'date_to', 'next_from', 'next_to'] as $k) {
      $d = is_array($in[$k] ?? null) ? '' : trim((string)($in[$k] ?? ''));
      $f[$k] = (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $d : '';
    }
    $f['status_id'] = crm_filtros_ids($in['status_id'] ?? []);
    $f['responsible_user_id'] = crm_filtros_ids($in['responsible_user_id'] ?? []);
    $states = [];
    foreach ((array)($in['state'] ?? []) as $s) {
      if (is_array($s)) continue;
      $s = strtoupper(trim((string)$s));
      if (in_array($s, ['PENDENTE', 'CONCLUIDO'], true)) $states[$s] = $s;
    }
    $f['state'] = array_values($states);
    return $f;
  }
}

if (!function_exists('crm_filtros_in_request')) {
  /** A URL traz uma pesquisa? (Formulário com "searched" ou algum campo do filtro, inclusive links antigos.) */
  function crm_filtros_in_request(array $get): bool {
    if (isset($get['searched'])) return true;
    foreach (crm_filtros_fields() as $k) if (array_key_exists($k, $get)) return true;
    return false;
  }
}

if (!function_exists('crm_filtros_load')) {
  function crm_filtros_load(PDO $pdo, int $companyId, int $userId): ?array {
    $key = crm_filtros_key($userId);
    if ($companyId <= 0 || $key === '') return null;
    try {
      $st = $pdo->prepare('SELECT cfg_json FROM app_config WHERE company_id=? AND cfg_key=? LIMIT 1');
      $st->execute([$companyId, $key]);
      $raw = $st->fetchColumn();
      if (!is_string($raw) || trim($raw) === '') return null;
      $j = json_decode($raw, true);
      return is_array($j) ? crm_filtros_normalize($j) : null;
    } catch (Throwable $e) {
      return null;
    }
  }
}

if (!function_exists('crm_filtros_save')) {
  /** Grava a pesquisa no usuário (só quando mudou). Nunca interrompe a tela. */
  function crm_filtros_save(PDO $pdo, int $companyId, int $userId, array $filters): void {
    $key = crm_filtros_key($userId);
    if ($companyId <= 0 || $key === '') return;
    try {
      $json = json_encode(crm_filtros_normalize($filters), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      if ($json === false) return;
      $st = $pdo->prepare('SELECT cfg_json FROM app_config WHERE company_id=? AND cfg_key=? LIMIT 1');
      $st->execute([$companyId, $key]);
      if ($st->fetchColumn() === $json) return;
      $pdo->prepare('INSERT INTO app_config (company_id, cfg_key, cfg_json, updated_at) VALUES (?,?,?,NOW()) ON DUPLICATE KEY UPDATE cfg_json=VALUES(cfg_json), updated_at=NOW()')
        ->execute([$companyId, $key, $json]);
    } catch (Throwable $e) {
      // Sem gravar, a tela continua funcionando (só não lembra a pesquisa).
    }
  }
}

if (!function_exists('crm_filtros_clear')) {
  function crm_filtros_clear(PDO $pdo, int $companyId, int $userId): void {
    $key = crm_filtros_key($userId);
    if ($companyId <= 0 || $key === '') return;
    try { $pdo->prepare('DELETE FROM app_config WHERE company_id=? AND cfg_key=?')->execute([$companyId, $key]); } catch (Throwable $e) {}
  }
}

if (!function_exists('crm_filtros_query')) {
  /** Parâmetros de URL da pesquisa (para links que devem manter os filtros). */
  function crm_filtros_query(array $f): string {
    $p = ['searched' => 1];
    foreach (crm_filtros_normalize($f) as $k => $v) {
      if ($v === '' || $v === []) continue;
      $p[$k] = $v;
    }
    return http_build_query($p);
  }
}

if (!function_exists('crm_filtros_multi')) {
  /**
   * Caixa de várias escolhas no padrão do filtro de Categorias de Produtos
   * (botão que abre a lista com caixinhas, procurar e Limpar). $options = [valor => texto].
   */
  function crm_filtros_multi(string $name, array $options, array $selected, string $allLabel, string $plural): string {
    $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $sel = array_map('strval', $selected);
    $chosen = [];
    foreach ($options as $v => $label) if (in_array((string)$v, $sel, true)) $chosen[] = (string)$label;
    $summary = !$chosen ? $allLabel : (count($chosen) === 1 ? $chosen[0] : count($chosen) . ' ' . $plural);
    $html = '<details class="crm-ms" data-all="' . $h($allLabel) . '" data-plural="' . $h($plural) . '">'
      . '<summary><span class="crm-ms-label">' . $h($summary) . '</span><span aria-hidden="true">▾</span></summary><div class="crm-ms-panel">';
    if (count($options) > 8) $html .= '<div class="crm-ms-tools"><input type="search" placeholder="Procurar" data-crm-ms-find><button type="button" class="crm-btn sm" data-crm-ms-clear>Limpar</button></div>';
    else $html .= '<div class="crm-ms-tools"><span class="crm-muted">Marque um ou mais</span><button type="button" class="crm-btn sm" data-crm-ms-clear>Limpar</button></div>';
    if (!$options) $html .= '<div class="crm-muted" style="font-size:12px">Nenhuma opção cadastrada.</div>';
    foreach ($options as $v => $label) {
      $html .= '<label data-name="' . $h(mb_strtolower((string)$label, 'UTF-8')) . '"><input type="checkbox" name="' . $h($name) . '[]" value="' . $h($v) . '"' . (in_array((string)$v, $sel, true) ? ' checked' : '') . '><span>' . $h($label) . '</span></label>';
    }
    return $html . '</div></details>';
  }
}
