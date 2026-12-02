<?php
declare(strict_types=1);

/**
 * Rotinas e Tarefas — V4: regras do Nexa Brain (module_code 'tarefas', semeadas por
 * db/20261202_rotinas_tarefas_v3.sql). Chamado por brain_actions_detect_rule para códigos TAREFAS_*.
 * Só detecta com o módulo do SaaS rotinas_tarefas ligado e a migração v1 aplicada; com o módulo
 * desligado as regras ficam escondidas (brain_actions_modulos_ocultos) e os alertas se resolvem.
 * Antes da primeira regra de cada análise, gera as rotinas do dia (assim as rotinas e o "Não feita"
 * andam mesmo sem ninguém abrir o sistema).
 */
require_once __DIR__ . '/tarefas_module.php';

if (!function_exists('tarefas_brain_ativo')) {
  function tarefas_brain_ativo(PDO $pdo, int $companyId): bool {
    if ($companyId <= 0 || !tf_ready($pdo)) return false;
    try {
      if (!function_exists('saas_company_has_module') && is_file(__DIR__ . '/saas_modules.php')) require_once __DIR__ . '/saas_modules.php';
      return function_exists('saas_company_has_module') && saas_company_has_module($pdo, $companyId, 'rotinas_tarefas');
    } catch (Throwable $e) {
      return false;
    }
  }
}

if (!function_exists('tarefas_brain_detectar')) {
  /** Alertas da regra $code (formato de brain_actions_upsert_alert). */
  function tarefas_brain_detectar(PDO $pdo, int $companyId, string $code, array $settings): array {
    if (!tarefas_brain_ativo($pdo, $companyId)) return [];
    static $gerou = [];
    if (empty($gerou[$companyId])) { $gerou[$companyId] = true; tf_rotinas_gerar($pdo, $companyId); }
    $num = static fn(string $k, float $d): float => is_numeric($settings[$k] ?? null) ? (float)$settings[$k] : $d;
    $max = max(1, min(200, (int)$num('max_alerts', 30)));
    $now = time();
    $out = [];
    $fmt = static fn(string $d): string => date('d/m', strtotime($d));
    $atraso = static function (string $prazo) use ($now): string {
      $min = max(1, (int)floor(($now - strtotime($prazo)) / 60));
      if ($min < 60) return 'há ' . $min . ' min';
      if ($min < 1440) return 'há ' . (int)floor($min / 60) . ' h';
      $d = (int)floor($min / 1440);
      return 'há ' . $d . ' dia' . ($d > 1 ? 's' : '');
    };

    switch ($code) {
      case 'TAREFAS_ATRASADAS':
        $limite = date('Y-m-d H:i:s', $now - (int)round(max(0, $num('hours', 1)) * 3600));
        $st = $pdo->prepare("SELECT t.id, t.titulo, t.prazo, t.responsavel_id, t.setor_id, s.nome AS setor_nome
          FROM rt_tarefas t LEFT JOIN rt_setores s ON s.id = t.setor_id AND s.company_id = t.company_id
          WHERE t.company_id = ? AND t.status IN ('A_FAZER','FAZENDO') AND t.prazo IS NOT NULL AND t.prazo < ?
          ORDER BY t.prazo, t.id LIMIT 2000");
        $st->execute([$companyId, $limite]);
        $grupos = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $t) {
          $k = (int)$t['responsavel_id'] > 0 ? 'u' . (int)$t['responsavel_id'] : 's' . (int)$t['setor_id'];
          $grupos[$k][] = $t;
        }
        foreach ($grupos as $k => $lista) {
          $first = $lista[0];
          $isUser = $k[0] === 'u';
          $nome = $isUser ? tf_user_name($pdo, $companyId, (int)$first['responsavel_id']) : ((string)($first['setor_nome'] ?? '') !== '' ? 'setor ' . $first['setor_nome'] : 'sem responsável');
          $n = count($lista);
          $itens = array_map(static fn($t) => '"' . $t['titulo'] . '" (' . $atraso((string)$t['prazo']) . ')', array_slice($lista, 0, 3));
          $velha = $now - strtotime((string)$first['prazo']) > 86400;
          $out[] = [
            'entity_type' => $isUser ? 'tf_usuario' : 'tf_setor',
            'entity_id' => $isUser ? (int)$first['responsavel_id'] : (int)$first['setor_id'],
            'severity' => $velha || $n >= 5 ? 'high' : 'warning',
            'title' => 'Tarefas atrasadas: ' . $nome,
            'description' => $n . ' tarefa' . ($n > 1 ? 's' : '') . ' atrasada' . ($n > 1 ? 's' : '') . ': ' . implode(', ', $itens) . ($n > 3 ? ' e mais ' . ($n - 3) . '.' : '.'),
            'action_url' => 'tarefas_quadro.php?' . http_build_query($isUser ? ['prazo' => 'atrasadas', 'responsavel' => (int)$first['responsavel_id']] : ['prazo' => 'atrasadas', 'responsavel' => 'sem'] + ((int)$first['setor_id'] ? ['setor' => (int)$first['setor_id']] : [])),
            'metric_value' => $n,
          ];
          if (count($out) >= $max) break;
        }
        return $out;

      case 'TAREFAS_ROTINA_NAO_FEITA':
        if (!tf_v2_ready($pdo)) return [];
        $dias = max(1, (int)$num('days', 7));
        $min = max(1, (int)$num('min_count', 2));
        $st = $pdo->prepare("SELECT t.origem_ref, t.data_ref, t.responsavel_id FROM rt_tarefas t
          WHERE t.company_id = ? AND t.origem = 'ROTINA' AND t.status = 'CANCELADA' AND t.cancelada_por IS NULL AND t.data_ref >= ?
          ORDER BY t.data_ref DESC");
        $st->execute([$companyId, date('Y-m-d', strtotime('-' . $dias . ' days', $now))]);
        $por = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $por[(int)$r['origem_ref']][] = $r;
        foreach ($por as $rid => $lista) {
          if (count($lista) < $min) continue;
          $rot = tf_rot_get($pdo, $companyId, $rid);
          if (!$rot || !(int)$rot['ativo']) continue;
          $quem = (int)$rot['responsavel_id'] ? tf_user_name($pdo, $companyId, (int)$rot['responsavel_id']) : ((string)($rot['setor_nome'] ?? '') !== '' ? 'setor ' . $rot['setor_nome'] : '');
          $out[] = [
            'entity_type' => 'tf_rotina', 'entity_id' => $rid, 'severity' => 'high',
            'title' => 'Rotina não feita: ' . $rot['titulo'],
            'description' => 'Não foi feita em ' . count($lista) . ' dia' . (count($lista) > 1 ? 's' : '') . ' dos últimos ' . $dias . ' (' . implode(', ', array_map(static fn($r) => $fmt((string)$r['data_ref']), array_slice($lista, 0, 5))) . ').' . ($quem !== '' ? ' Responsável: ' . $quem . '.' : ''),
            'action_url' => 'tarefas_rotina.php?id=' . $rid,
            'metric_value' => count($lista),
          ];
          if (count($out) >= $max) break;
        }
        return $out;

      case 'TAREFAS_SEM_RESPONSAVEL':
        $limite = date('Y-m-d H:i:s', $now - (int)round(max(0, $num('hours', 4)) * 3600));
        $st = $pdo->prepare("SELECT COUNT(*) AS n, MIN(created_at) AS mais_antiga FROM rt_tarefas
          WHERE company_id = ? AND status = 'A_FAZER' AND responsavel_id IS NULL AND created_at < ?");
        $st->execute([$companyId, $limite]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $n = (int)($r['n'] ?? 0);
        if ($n === 0) return [];
        return [[
          'entity_type' => 'company', 'reference_key' => 'tf_sem_responsavel', 'severity' => 'warning',
          'title' => $n . ' tarefa' . ($n > 1 ? 's' : '') . ' de setor sem ninguém pegar',
          'description' => 'Tarefas passadas para um setor que ninguém começou' . (!empty($r['mais_antiga']) ? ' (a mais antiga foi criada ' . $atraso((string)$r['mais_antiga']) . ')' : '') . '.',
          'action_url' => 'tarefas_quadro.php?responsavel=sem',
          'metric_value' => $n,
        ]];

      case 'TAREFAS_CUMPRIMENTO_BAIXO':
        $dias = max(1, (int)$num('days', 30));
        $minPct = max(1, min(100, (int)$num('min_pct', 70)));
        $minTasks = max(1, (int)$num('min_tasks', 5));
        $desde = date('Y-m-d H:i:s', strtotime('-' . $dias . ' days', $now));
        $st = $pdo->prepare("SELECT responsavel_id,
            SUM(status = 'CONCLUIDA' AND prazo IS NOT NULL AND concluida_em >= ?) AS concl,
            SUM(status = 'CONCLUIDA' AND prazo IS NOT NULL AND concluida_em >= ? AND concluida_em <= prazo) AS no_prazo,
            SUM(status = 'CANCELADA' AND origem = 'ROTINA' AND cancelada_por IS NULL AND cancelada_em >= ?) AS nao_feitas
          FROM rt_tarefas WHERE company_id = ? AND responsavel_id IS NOT NULL GROUP BY responsavel_id");
        $st->execute([$desde, $desde, $desde, $companyId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
          $uid = (int)$r['responsavel_id'];
          $total = (int)$r['concl'] + (int)$r['nao_feitas'];
          if ($total < $minTasks || !isset(tf_users($pdo, $companyId)[$uid])) continue;
          $pct = (int)round((int)$r['no_prazo'] * 100 / $total);
          if ($pct >= $minPct) continue;
          $out[] = [
            'entity_type' => 'tf_usuario_cumprimento', 'entity_id' => $uid, 'severity' => 'warning',
            'title' => 'Cumprimento baixo: ' . tf_user_name($pdo, $companyId, $uid) . ' (' . $pct . '% no prazo)',
            'description' => 'Nos últimos ' . $dias . ' dias: ' . (int)$r['no_prazo'] . ' de ' . $total . ' tarefas com prazo feitas no prazo' . ((int)$r['nao_feitas'] > 0 ? ', ' . (int)$r['nao_feitas'] . ' rotina(s) não feita(s)' : '') . '. Meta: ' . $minPct . '%.',
            'action_url' => 'tarefas_quadro.php?responsavel=' . $uid,
            'metric_value' => $pct,
          ];
          if (count($out) >= $max) break;
        }
        return $out;
    }
    return [];
  }
}
