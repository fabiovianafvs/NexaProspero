<?php
declare(strict_types=1);

/**
 * Rotinas e Tarefas — V5 Indicadores e cultura (sem migração). Carregado no fim de config/tarefas_module.php.
 *
 * Regra única dos indicadores ("% no prazo"): entram as tarefas cujo PRAZO venceu dentro do período
 * (prazo entre o início e o fim do período, nunca depois de agora). Cada uma é:
 *  - no prazo: concluída até o prazo;
 *  - fora do prazo: concluída depois do prazo, "Não feita" (rotina encerrada sozinha) ou ainda aberta (atrasada);
 *  - fora da conta: cancelada por alguém (cancelada_por preenchido) e tarefas sem prazo.
 * % no prazo = no prazo ÷ (no prazo + fora do prazo). A pessoa é o responsável; tarefa de setor ainda sem
 * responsável conta só para o setor. Só leitura; toda consulta filtra por company_id.
 */

if (!function_exists('tf_ind_vazio')) {
  function tf_ind_vazio(): array {
    return ['vencidas' => 0, 'no_prazo' => 0, 'concl_atraso' => 0, 'nao_feitas' => 0, 'abertas_atraso' => 0, 'rot_vencidas' => 0, 'rot_feitas' => 0, 'pct' => null];
  }
  function tf_ind_fechar(array $a): array {
    $a['pct'] = $a['vencidas'] > 0 ? (int)round($a['no_prazo'] * 100 / $a['vencidas']) : null;
    return $a;
  }
  /** Primeiro e último dia do mês AAAA-MM (mês inválido = mês atual). */
  function tf_ind_mes(string $ym): array {
    if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $ym)) $ym = date('Y-m');
    $ini = $ym . '-01';
    return [$ym, $ini, date('Y-m-t', strtotime($ini))];
  }
  function tf_ind_mes_label(string $ym): string {
    $m = ['01' => 'janeiro', '02' => 'fevereiro', '03' => 'março', '04' => 'abril', '05' => 'maio', '06' => 'junho', '07' => 'julho', '08' => 'agosto', '09' => 'setembro', '10' => 'outubro', '11' => 'novembro', '12' => 'dezembro'];
    return ($m[substr($ym, 5, 2)] ?? $ym) . '/' . substr($ym, 0, 4);
  }
}

if (!function_exists('tf_ind_periodo')) {
  /**
   * Indicadores do período [AAAA-MM-DD, AAAA-MM-DD]: total, por pessoa, por setor e por rotina,
   * concluídas no período (todas, com e sem prazo) e tempo médio para concluir as avulsas.
   */
  function tf_ind_periodo(PDO $pdo, int $companyId, string $ini, string $fim): array {
    $nowTs = time();
    $de = $ini . ' 00:00:00';
    $ate = min(strtotime($fim . ' 23:59:59'), $nowTs);
    $out = ['ini' => $ini, 'fim' => $fim, 'total' => tf_ind_vazio(), 'pessoas' => [], 'setores' => [], 'rotinas' => [], 'concluidas' => 0, 'horas_media' => null];
    if (!tf_ready($pdo) || strtotime($de) > $ate) return $out;
    $ateStr = date('Y-m-d H:i:s', $ate);
    $st = $pdo->prepare("SELECT id, responsavel_id, setor_id, origem, origem_ref, status, prazo, concluida_em, cancelada_por
      FROM rt_tarefas WHERE company_id = ? AND prazo IS NOT NULL AND prazo >= ? AND prazo <= ?");
    $st->execute([$companyId, $de, $ateStr]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $t) {
      $status = (string)$t['status'];
      if ($status === 'CANCELADA' && $t['cancelada_por'] !== null) continue; // cancelada por alguém: fora da conta
      $c = ['no_prazo' => 0, 'concl_atraso' => 0, 'nao_feitas' => 0, 'abertas_atraso' => 0];
      if ($status === 'CONCLUIDA') {
        if (strtotime((string)$t['concluida_em']) <= strtotime((string)$t['prazo'])) $c['no_prazo'] = 1; else $c['concl_atraso'] = 1;
      } elseif ($status === 'CANCELADA') {
        $c['nao_feitas'] = 1;
      } else {
        $c['abertas_atraso'] = 1;
      }
      $rot = (string)$t['origem'] === 'ROTINA';
      $somar = static function (array &$a) use ($c, $rot, $status): void {
        $a['vencidas']++;
        foreach ($c as $k => $v) $a[$k] += $v;
        if ($rot) { $a['rot_vencidas']++; if ($status === 'CONCLUIDA') $a['rot_feitas']++; }
      };
      $somar($out['total']);
      if ((int)$t['responsavel_id'] > 0) {
        $u = (int)$t['responsavel_id'];
        if (!isset($out['pessoas'][$u])) $out['pessoas'][$u] = tf_ind_vazio();
        $somar($out['pessoas'][$u]);
      }
      if ((int)$t['setor_id'] > 0) {
        $s = (int)$t['setor_id'];
        if (!isset($out['setores'][$s])) $out['setores'][$s] = tf_ind_vazio();
        $somar($out['setores'][$s]);
      }
      if ($rot && (int)$t['origem_ref'] > 0) {
        $r = (int)$t['origem_ref'];
        if (!isset($out['rotinas'][$r])) $out['rotinas'][$r] = tf_ind_vazio();
        $somar($out['rotinas'][$r]);
      }
    }
    $out['total'] = tf_ind_fechar($out['total']);
    foreach (['pessoas', 'setores', 'rotinas'] as $g) foreach ($out[$g] as $k => $a) $out[$g][$k] = tf_ind_fechar($a);
    $st = $pdo->prepare("SELECT COUNT(*) AS n,
        AVG(CASE WHEN origem <> 'ROTINA' THEN TIMESTAMPDIFF(MINUTE, created_at, concluida_em) END) AS media_min
      FROM rt_tarefas WHERE company_id = ? AND status = 'CONCLUIDA' AND concluida_em >= ? AND concluida_em <= ?");
    $st->execute([$companyId, $de, $ateStr]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $out['concluidas'] = (int)($r['n'] ?? 0);
    $out['horas_media'] = ($r['media_min'] ?? null) !== null ? round((float)$r['media_min'] / 60, 1) : null;
    return $out;
  }

  /**
   * Ranking das pessoas do período: % no prazo (desc), depois mais tarefas no prazo.
   * Quem tem menos de $min tarefas vencidas aparece no fim, sem posição ("poucas tarefas").
   */
  function tf_ind_ranking(PDO $pdo, int $companyId, array $periodo, int $min = 5): array {
    $rows = [];
    foreach ($periodo['pessoas'] as $uid => $a) $rows[] = $a + ['user_id' => (int)$uid, 'nome' => tf_user_name($pdo, $companyId, (int)$uid), 'qualifica' => $a['vencidas'] >= $min];
    usort($rows, static fn($x, $y) => [$y['qualifica'], $y['pct'] ?? -1, $y['no_prazo'], $x['nome']] <=> [$x['qualifica'], $x['pct'] ?? -1, $x['no_prazo'], $y['nome']]);
    $pos = 0;
    foreach ($rows as &$r) $r['posicao'] = $r['qualifica'] ? ++$pos : null;
    unset($r);
    return $rows;
  }

  /** Últimos $n meses terminando em $ym: [AAAA-MM => tf_ind_periodo]. */
  function tf_ind_historico(PDO $pdo, int $companyId, string $ym, int $n = 6): array {
    $out = [];
    $base = strtotime($ym . '-01');
    for ($i = $n - 1; $i >= 0; $i--) {
      $m = date('Y-m', strtotime('-' . $i . ' months', $base));
      [, $ini, $fim] = tf_ind_mes($m);
      $out[$m] = tf_ind_periodo($pdo, $companyId, $ini, $fim);
    }
    return $out;
  }

  /** Mensagem padrão de reconhecimento (enviada pelo Chat interno, editável na tela). */
  function tf_ind_parabens_texto(string $nome, array $a, string $ym): string {
    $primeiro = trim(explode(' ', trim($nome))[0] ?? '') ?: $nome;
    return '🏆 Parabéns, ' . $primeiro . '! Em ' . tf_ind_mes_label($ym) . ' você fez ' . (int)$a['pct'] . '% das suas tarefas no prazo ('
      . (int)$a['no_prazo'] . ' de ' . (int)$a['vencidas'] . '). Obrigado pelo capricho e pela dedicação!';
  }
}
