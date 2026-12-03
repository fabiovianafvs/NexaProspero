<?php
declare(strict_types=1);

/**
 * NFS-e Nacional — alíquotas do mês na Tributação de serviço (funções nfse_rates_*).
 *
 * A contabilidade manda todo mês três alíquotas para o Simples Nacional:
 *  - sem retenção  = fiscal_tax_profiles.iss_rate (já existia);
 *  - com retenção  = iss_rate_withheld (vai no pAliq quando o ISS é retido);
 *  - do Simples    = sn_total_tax_rate (vai no pTotTribSN; vazio = a de Configurações fiscais).
 * Com nfse_rates_live = 1, a emissão da NFS-e Nacional lê estas alíquotas direto da tributação
 * ligada ao serviço (nfse_emitter_order_context), sem copiar para os serviços pelo Utilitários.
 * Migração: db/20261203_nfse_aliquotas_tributacao_v1.sql (sem ela nada muda).
 */

if (!function_exists('nfse_rates_ready')) {
  function nfse_rates_ready(PDO $pdo): bool {
    static $ok = [];
    $k = spl_object_id($pdo);
    if (isset($ok[$k])) return $ok[$k];
    try { $pdo->query('SELECT nfse_rates_live, iss_rate_withheld, sn_total_tax_rate, nfse_rates_updated_at FROM fiscal_tax_profiles WHERE 1=0'); return $ok[$k] = true; }
    catch (Throwable $e) { return $ok[$k] = false; }
  }
}

if (!function_exists('nfse_rates_decimal')) {
  /** "4,82" / "4.82" / "" → float|null (null = em branco). Só 0 a 100. */
  function nfse_rates_decimal($v): ?float {
    $v = trim(str_replace(['%', ' '], '', (string)$v));
    if ($v === '') return null;
    if (str_contains($v, ',')) $v = str_replace(['.', ','], ['', '.'], $v);
    if (!is_numeric($v)) throw new InvalidArgumentException('Alíquota inválida: ' . $v);
    $f = round((float)$v, 4);
    if ($f < 0 || $f > 100) throw new InvalidArgumentException('A alíquota deve ficar entre 0 e 100%.');
    return $f;
  }
}

if (!function_exists('nfse_rates_apply_item')) {
  /**
   * Troca a alíquota do item pela da tributação (se a tributação estiver com "usar na NFS-e
   * Nacional" ligado). Espera as colunas tp_* da consulta do nfse_emitter_order_context e o
   * iss_withheld já decidido (regra do cliente incluída). Devolve o item.
   */
  function nfse_rates_apply_item(array $item): array {
    if ((int)($item['tp_nfse_rates_live'] ?? 0) !== 1) return $item;
    $without = (float)($item['tp_iss_rate'] ?? 0);
    $with = $item['tp_iss_rate_withheld'] ?? null;
    $with = $with !== null && $with !== '' && (float)$with > 0 ? (float)$with : $without;
    $item['iss_rate_product'] = $item['iss_rate'] ?? null;
    $item['iss_rate'] = !empty($item['iss_withheld']) ? $with : $without;
    $item['iss_rate_source'] = 'TRIBUTACAO';
    return $item;
  }
}

if (!function_exists('nfse_rates_sn_total')) {
  /** % do Simples Nacional da tributação (pTotTribSN) ou null quando não usa / em branco. */
  function nfse_rates_sn_total(array $item): ?float {
    if ((int)($item['tp_nfse_rates_live'] ?? 0) !== 1) return null;
    $v = $item['tp_sn_total_tax_rate'] ?? null;
    return $v !== null && $v !== '' && (float)$v > 0 ? round((float)$v, 2) : null;
  }
}

if (!function_exists('nfse_rates_service_profiles')) {
  /** Tributações de serviço da empresa (para o quadro "Alíquotas da NFS-e do mês"). */
  function nfse_rates_service_profiles(PDO $pdo, int $companyId): array {
    if (!nfse_rates_ready($pdo)) return [];
    $st = $pdo->prepare("SELECT id, code, name, is_active, iss_rate, iss_rate_withheld, sn_total_tax_rate, nfse_rates_live, nfse_rates_updated_at,
        (SELECT COUNT(*) FROM fiscal_product_tax fpt WHERE fpt.company_id = tp.company_id AND fpt.tax_profile_id = tp.id) AS servicos
      FROM fiscal_tax_profiles tp WHERE tp.company_id = ? AND (tp.profile_type = 'SERVICE' OR tp.tax_mode = 'ISS') ORDER BY tp.is_active DESC, tp.name, tp.id");
    $st->execute([$companyId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
  }
}

if (!function_exists('nfse_rates_save')) {
  /**
   * Grava as alíquotas do mês. $rows = [id => [sem, com, simples, live]]. Só tributações de
   * serviço da empresa. Devolve quantas mudaram.
   */
  function nfse_rates_save(PDO $pdo, int $companyId, array $rows): int {
    if (!nfse_rates_ready($pdo)) throw new RuntimeException('Aplique "NFS-e - Alíquotas do mês na Tributação v1" no Atualizador do Banco.');
    $profiles = [];
    foreach (nfse_rates_service_profiles($pdo, $companyId) as $p) $profiles[(int)$p['id']] = $p;
    $changed = 0;
    $upd = $pdo->prepare('UPDATE fiscal_tax_profiles SET iss_rate = ?, iss_rate_withheld = ?, sn_total_tax_rate = ?, nfse_rates_live = ?, nfse_rates_updated_at = ?, updated_at = NOW() WHERE company_id = ? AND id = ?');
    foreach ($rows as $id => $r) {
      $id = (int)$id;
      if (!isset($profiles[$id]) || !is_array($r)) continue;
      $p = $profiles[$id];
      $without = nfse_rates_decimal($r['sem'] ?? '') ?? 0.0;
      $with = nfse_rates_decimal($r['com'] ?? '');
      $sn = nfse_rates_decimal($r['simples'] ?? '');
      $live = !empty($r['live']) ? 1 : 0;
      $same = abs((float)$p['iss_rate'] - $without) < 0.00005
        && (($p['iss_rate_withheld'] === null && $with === null) || ($p['iss_rate_withheld'] !== null && $with !== null && abs((float)$p['iss_rate_withheld'] - $with) < 0.00005))
        && (($p['sn_total_tax_rate'] === null && $sn === null) || ($p['sn_total_tax_rate'] !== null && $sn !== null && abs((float)$p['sn_total_tax_rate'] - $sn) < 0.005))
        && (int)$p['nfse_rates_live'] === $live;
      if ($same) continue;
      $upd->execute([$without, $with, $sn !== null ? round($sn, 2) : null, $live, date('Y-m-d H:i:s'), $companyId, $id]);
      $changed++;
    }
    return $changed;
  }
}
