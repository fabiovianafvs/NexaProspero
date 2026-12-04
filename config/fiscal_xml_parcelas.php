<?php
declare(strict_types=1);

/**
 * Entrada de nota por XML — parcelas editáveis antes de gerar a entrada (sem migração).
 *
 * As parcelas ficam em `fiscal_xml_imports.payment_json` (é dali que a geração do Contas a
 * Pagar lê, em fiscal_xml_generate_entry → fiscal_xml_installments). A tela grava as datas,
 * números e valores alterados nesse mesmo campo, só enquanto a entrada não foi gerada.
 * A soma precisa fechar com o total das parcelas originais do XML (vDup) ou, sem elas, com
 * o total da nota. "Restaurar do XML" lê de novo o <cobr> do XML guardado (xml_content).
 */

require_once __DIR__ . '/fiscal_module.php';

if (!function_exists('fiscal_xml_parcelas_original')) {
  /** Parcelas como vieram no XML guardado; null se não houver XML (entrada manual). */
  function fiscal_xml_parcelas_original(array $xml): ?array {
    $raw = (string)($xml['xml_content'] ?? '');
    if (trim($raw) === '' || !function_exists('fiscal_xml_parse_file')) return null;
    $tmp = tempnam(sys_get_temp_dir(), 'nxparc');
    if ($tmp === false) return null;
    try {
      file_put_contents($tmp, $raw);
      $data = fiscal_xml_parse_file($tmp, 'nota.xml');
      $rows = is_array($data['installments'] ?? null) ? $data['installments'] : [];
      return $rows ?: null;
    } catch (Throwable $e) {
      return null;
    } finally {
      @unlink($tmp);
    }
  }
}

if (!function_exists('fiscal_xml_parcelas_total_ref')) {
  /** Total que as parcelas precisam somar. */
  function fiscal_xml_parcelas_total_ref(array $xml, ?array $original): float {
    if ($original) {
      $t = 0.0;
      foreach ($original as $r) $t += (float)($r['amount'] ?? 0);
      if ($t > 0) return round($t, 2);
    }
    return round((float)($xml['total_invoice'] ?? 0), 2);
  }
}

if (!function_exists('fiscal_xml_parcelas_editadas')) {
  /** true quando as parcelas gravadas são diferentes das do XML. */
  function fiscal_xml_parcelas_editadas(array $current, ?array $original): bool {
    if ($original === null) return false;
    $norm = static function (array $rows): array {
      return array_map(static fn($r) => [trim((string)($r['number'] ?? '')), (string)($r['due_date'] ?? ''), number_format((float)($r['amount'] ?? 0), 2, '.', '')], array_values($rows));
    };
    return $norm($current) !== $norm($original);
  }
}

if (!function_exists('fiscal_xml_parcelas_save')) {
  /**
   * Grava as parcelas informadas na tela. $post = ['number'=>[], 'due_date'=>[], 'amount'=>[]].
   * Recusa se a entrada já foi gerada ou se a soma não fechar com o total de referência.
   */
  function fiscal_xml_parcelas_save(PDO $pdo, int $companyId, int $xmlId, array $post): array {
    $numbers = array_values((array)($post['number'] ?? []));
    $dues = array_values((array)($post['due_date'] ?? []));
    $amounts = array_values((array)($post['amount'] ?? []));
    $rows = [];
    $n = max(count($numbers), count($dues), count($amounts));
    if ($n > 120) throw new RuntimeException('No máximo 120 parcelas.');
    for ($i = 0; $i < $n; $i++) {
      $amountRaw = trim((string)($amounts[$i] ?? ''));
      $dueRaw = trim((string)($dues[$i] ?? ''));
      $num = trim(preg_replace('/\s+/', ' ', (string)($numbers[$i] ?? '')) ?? '');
      if ($amountRaw === '' && $dueRaw === '' && $num === '') continue;
      $amount = round(fiscal_xml_parse_decimal($amountRaw, 0.0), 2);
      $due = (string)(fiscal_xml_date($dueRaw) ?? '');
      $label = 'Parcela ' . ($num !== '' ? $num : (string)($i + 1));
      if ($amount <= 0) throw new RuntimeException($label . ': informe um valor maior que zero.');
      if ($due === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) throw new RuntimeException($label . ': informe o vencimento.');
      if ($num === '') $num = str_pad((string)(count($rows) + 1), 3, '0', STR_PAD_LEFT);
      $rows[] = ['number' => mb_substr($num, 0, 20, 'UTF-8'), 'due_date' => $due, 'amount' => $amount];
    }
    if (!$rows) throw new RuntimeException('Informe ao menos uma parcela.');

    $pdo->beginTransaction();
    try {
      $st = $pdo->prepare('SELECT * FROM fiscal_xml_imports WHERE company_id=? AND id=? LIMIT 1 FOR UPDATE');
      $st->execute([$companyId, $xmlId]);
      $xml = $st->fetch(PDO::FETCH_ASSOC);
      if (!$xml) throw new RuntimeException('Nota não encontrada nesta empresa.');
      if ((string)($xml['status'] ?? '') === 'ENTRADA_GERADA') throw new RuntimeException('A entrada já foi gerada: altere as parcelas no Contas a Pagar ou desfaça a entrada.');
      $ref = fiscal_xml_parcelas_total_ref($xml, fiscal_xml_parcelas_original($xml));
      $sum = round(array_sum(array_column($rows, 'amount')), 2);
      if ($ref > 0 && abs($sum - $ref) > 0.01) {
        throw new RuntimeException('A soma das parcelas (R$ ' . number_format($sum, 2, ',', '.') . ') precisa fechar com o total da nota (R$ ' . number_format($ref, 2, ',', '.') . ').');
      }
      $pdo->prepare('UPDATE fiscal_xml_imports SET payment_json=?, updated_at=NOW() WHERE company_id=? AND id=?')
        ->execute([json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $companyId, $xmlId]);
      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
    return $rows;
  }
}

if (!function_exists('fiscal_xml_parcelas_restore')) {
  function fiscal_xml_parcelas_restore(PDO $pdo, int $companyId, int $xmlId): array {
    $xml = fiscal_xml_get($pdo, $companyId, $xmlId);
    if (!$xml) throw new RuntimeException('Nota não encontrada nesta empresa.');
    if ((string)($xml['status'] ?? '') === 'ENTRADA_GERADA') throw new RuntimeException('A entrada já foi gerada.');
    $original = fiscal_xml_parcelas_original($xml);
    if ($original === null) throw new RuntimeException('Esta nota não tem o XML guardado para restaurar as parcelas.');
    $pdo->prepare("UPDATE fiscal_xml_imports SET payment_json=?, updated_at=NOW() WHERE company_id=? AND id=? AND status<>'ENTRADA_GERADA'")
      ->execute([json_encode($original, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $companyId, $xmlId]);
    return $original;
  }
}
