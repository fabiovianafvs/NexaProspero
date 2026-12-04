<?php
declare(strict_types=1);

/**
 * Devolução a fornecedor feita por empresa do Simples Nacional (CRT 1): destaque do ICMS.
 *
 * Resolução CGSN 140/2018, art. 59, §§ 7º e 9º: na devolução a contribuinte NÃO optante pelo
 * Simples, a NF-e da ME/EPP destaca a base e o ICMS nos campos próprios, com o CSOSN 900, para o
 * fornecedor estornar o crédito. Sem o CSOSN 900 o Nexa zera o ICMS próprio da nota do Simples
 * (e o espelho/DANFE sai sem base e sem valor).
 *
 * Quem é "não optante": o regime em Pessoas (finance_people.tax_regime: Lucro Real, Lucro
 * Presumido ou Regime Híbrido) ou, sem regime informado, o CRT 2/3 da nota de compra.
 * Pessoa marcada como Simples Nacional ou MEI = não destaca (devolução a outro optante).
 */

if (!function_exists('fiscal_dev_icms_regime')) {
  /** Regime tributário da pessoa ('' = não informado ou coluna ainda não criada). */
  function fiscal_dev_icms_regime(PDO $pdo, int $companyId, int $personId): string {
    if ($personId <= 0) return '';
    try {
      if (!fiscal_column_exists($pdo, 'finance_people', 'tax_regime')) return '';
      $st = $pdo->prepare('SELECT tax_regime FROM finance_people WHERE company_id=? AND id=? LIMIT 1');
      $st->execute([$companyId, $personId]);
      return strtoupper(trim((string)($st->fetchColumn() ?: '')));
    } catch (Throwable $e) { return ''; }
  }
}

if (!function_exists('fiscal_dev_icms_xml_crt')) {
  /** CRT do emitente de um XML de NF-e (1 = Simples, 2 = Simples excesso, 3 = regime normal, 4 = MEI). */
  function fiscal_dev_icms_xml_crt(string $xml): string {
    if ($xml !== '' && preg_match('/<(?:[A-Za-z_][\w.-]*:)?emit\b.*?<(?:[A-Za-z_][\w.-]*:)?CRT>\s*(\d)\s*</is', $xml, $m)) return $m[1];
    return '';
  }
}

if (!function_exists('fiscal_dev_icms_destacar')) {
  /**
   * true = destacar o ICMS (CSOSN 900); false = não destacar; null = não dá para saber
   * (aí vale o que foi digitado: com base/valor do ICMS informados, destaca).
   * Só se aplica à empresa do Simples Nacional (CRT 1).
   */
  function fiscal_dev_icms_destacar(string $companyCrt, string $regime, string $purchaseCrt = ''): ?bool {
    if ((preg_replace('/\D+/', '', $companyCrt) ?: '') !== '1') return false;
    $regime = strtoupper(trim($regime));
    if (in_array($regime, ['LUCRO_REAL', 'LUCRO_PRESUMIDO', 'REGIME_HIBRIDO'], true)) return true;
    if (in_array($regime, ['SIMPLES_NACIONAL', 'MEI'], true)) return false;
    if (in_array($purchaseCrt, ['2', '3'], true)) return true;
    if (in_array($purchaseCrt, ['1', '4'], true)) return false;
    return null;
  }
}

if (!function_exists('fiscal_dev_icms_regime_label')) {
  function fiscal_dev_icms_regime_label(string $regime): string {
    return [
      'LUCRO_REAL' => 'Lucro Real', 'LUCRO_PRESUMIDO' => 'Lucro Presumido', 'REGIME_HIBRIDO' => 'Regime Híbrido',
      'SIMPLES_NACIONAL' => 'Simples Nacional', 'MEI' => 'MEI',
    ][strtoupper($regime)] ?? '';
  }
}
