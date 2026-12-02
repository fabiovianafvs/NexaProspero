<?php
declare(strict_types=1);

/**
 * Rotinas e Tarefas — V3 (sem migração): as tarefas de hoje fora das telas do módulo.
 * Carregado no fim de config/tarefas_module.php. Usado na tela de início (admin/area_trabalho.php,
 * via admin/_tarefas_widget.php), no Bater Ponto (admin/ponto_bater.php) e no terminal do ponto
 * (ponto.php). Nada aqui grava, a não ser a geração das rotinas do dia (tf_rotinas_gerar).
 * Tudo falha em silêncio: nunca pode atrapalhar o início do sistema nem o registro do ponto.
 */

if (!function_exists('tf_user_pode')) {
  /**
   * O usuário usa Rotinas e Tarefas? Sem depender da sessão (o terminal do ponto não tem login):
   * módulo do SaaS ligado + usuário ativo da empresa + administrador ou permissão no perfil.
   * Devolve [pode, gestor].
   */
  function tf_user_pode(PDO $pdo, int $companyId, int $userId): array {
    if ($companyId <= 0 || $userId <= 0 || !tf_ready($pdo)) return [false, false];
    try {
      if (function_exists('saas_company_has_module') && !saas_company_has_module($pdo, $companyId, 'rotinas_tarefas')) return [false, false];
      $st = $pdo->prepare('SELECT * FROM users WHERE id = ? AND company_id = ? LIMIT 1');
      $st->execute([$userId, $companyId]);
      $u = $st->fetch(PDO::FETCH_ASSOC);
      if (!$u || (int)($u['is_active'] ?? 0) !== 1) return [false, false];
      if (in_array((string)($u['role'] ?? ''), ['company_admin', 'platform_admin'], true)) return [true, true];
      $profileId = (int)($u['profile_id'] ?? 0);
      if ($profileId <= 0) return [false, false];
      if (function_exists('access_profile_permissions')) {
        $perms = access_profile_permissions($pdo, $companyId, $profileId);
      } else {
        $p = $pdo->prepare('SELECT permissions_json FROM user_profiles WHERE company_id = ? AND id = ? AND is_active = 1 LIMIT 1');
        $p->execute([$companyId, $profileId]);
        $perms = json_decode((string)($p->fetchColumn() ?: ''), true);
        $perms = is_array($perms) ? array_map('strval', $perms) : [];
      }
      $gestor = in_array('tarefas_equipe', $perms, true);
      return [$gestor || in_array('tarefas', $perms, true), $gestor];
    } catch (Throwable $e) {
      error_log('[tarefas] permissão: ' . $e->getMessage());
      return [false, false];
    }
  }
}

if (!function_exists('tf_hoje')) {
  /**
   * Tarefas abertas da pessoa (dela e do setor dela) para hoje: atrasadas + com prazo hoje.
   * Gera antes as rotinas do dia. Devolve contagens e os primeiros $limit itens (por prazo).
   */
  function tf_hoje(PDO $pdo, int $companyId, int $userId, int $limit = 5): array {
    $out = ['atrasadas' => 0, 'hoje' => 0, 'pendentes' => 0, 'proximas' => 0, 'sem_prazo' => 0, 'itens' => []];
    if (!tf_ready($pdo)) return $out;
    tf_rotinas_gerar($pdo, $companyId);
    $rows = tf_list($pdo, $companyId, $userId, false, ['escopo' => 'minhas', 'status' => ['A_FAZER', 'FAZENDO'], 'limit' => 300]);
    foreach ($rows as $r) {
      $e = (string)$r['prazo_estado'];
      if ($e === 'atrasada') $out['atrasadas']++;
      elseif ($e === 'hoje') $out['hoje']++;
      elseif ($e === 'proxima') $out['proximas']++;
      else $out['sem_prazo']++;
      if (($e === 'atrasada' || $e === 'hoje') && count($out['itens']) < $limit) {
        $n = (int)($r['n_itens'] ?? 0);
        $out['itens'][] = [
          'id' => (int)$r['id'],
          'titulo' => (string)$r['titulo'],
          'prazo' => tf_prazo_label($r),
          'estado' => $e,
          'fazendo' => (string)$r['status'] === 'FAZENDO',
          'rotina' => (string)$r['origem'] === 'ROTINA',
          'checklist' => $n > 0 ? ($n - (int)($r['n_itens_pend'] ?? 0)) . '/' . $n : '',
          'sem_responsavel' => (int)$r['responsavel_id'] === 0,
        ];
      }
    }
    $out['pendentes'] = $out['atrasadas'] + $out['hoje'];
    return $out;
  }

  /** Visão do gestor: atrasadas e de hoje da equipe, sem responsável e rotinas de hoje feitas/total. */
  function tf_equipe_hoje(PDO $pdo, int $companyId): array {
    $out = ['atrasadas' => 0, 'hoje' => 0, 'sem_responsavel' => 0, 'rotinas_total' => 0, 'rotinas_feitas' => 0];
    if (!tf_ready($pdo)) return $out;
    $now = date('Y-m-d H:i:s');
    $st = $pdo->prepare("SELECT
        COALESCE(SUM(prazo IS NOT NULL AND prazo < ?), 0) AS atrasadas,
        COALESCE(SUM(prazo >= ? AND prazo <= ?), 0) AS hoje,
        COALESCE(SUM(responsavel_id IS NULL), 0) AS sem_responsavel
      FROM rt_tarefas WHERE company_id = ? AND status IN ('A_FAZER','FAZENDO')");
    $st->execute([$now, $now, date('Y-m-d 23:59:59'), $companyId]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    foreach (['atrasadas', 'hoje', 'sem_responsavel'] as $k) $out[$k] = (int)($r[$k] ?? 0);
    if (tf_v2_ready($pdo)) {
      $st = $pdo->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(status = 'CONCLUIDA'), 0) AS feitas FROM rt_tarefas WHERE company_id = ? AND origem = 'ROTINA' AND data_ref = ?");
      $st->execute([$companyId, date('Y-m-d')]);
      $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
      $out['rotinas_total'] = (int)($r['total'] ?? 0);
      $out['rotinas_feitas'] = (int)($r['feitas'] ?? 0);
    }
    return $out;
  }
}

if (!function_exists('tf_ponto_integrado')) {
  /** Ponto Eletrônico > Configurações: "Utiliza Rotinas e Tarefas integrado ao Ponto Eletrônico" (desligado por padrão). */
  function tf_ponto_integrado(PDO $pdo, int $companyId): bool {
    try {
      return function_exists('ponto_config') && !empty(ponto_config($pdo, $companyId)['tarefas_integrado']);
    } catch (Throwable $e) {
      return false;
    }
  }
}

if (!function_exists('tf_ponto_resumo')) {
  /**
   * Resumo para mostrar logo depois de bater o ponto (Bater Ponto e terminal), só com a opção
   * "Utiliza Rotinas e Tarefas integrado ao Ponto Eletrônico" ligada (tf_ponto_integrado):
   *  - entrada / volta do intervalo: "Suas tarefas de hoje" (só se houver);
   *  - saída: "Antes de ir embora…" com o que ficou aberto, ou "tudo certo";
   *  - saída para intervalo: nada.
   * null = não mostrar. Nunca lança erro.
   */
  function tf_ponto_resumo(PDO $pdo, int $companyId, int $userId, string $intencao): ?array {
    try {
      if ($intencao === 'SAIDA_INTERVALO' || !tf_ponto_integrado($pdo, $companyId)) return null;
      [$pode] = tf_user_pode($pdo, $companyId, $userId);
      if (!$pode) return null;
      $h = tf_hoje($pdo, $companyId, $userId, 5);
      $n = $h['pendentes'];
      $atr = $h['atrasadas'] > 0 ? ' · ' . $h['atrasadas'] . ' atrasada' . ($h['atrasadas'] > 1 ? 's' : '') : '';
      if ($intencao === 'SAIDA') {
        if ($n === 0) return ['tipo' => 'ok', 'titulo' => 'Tudo certo: nenhuma tarefa de hoje ficou em aberto. Bom descanso!', 'itens' => [], 'mais' => 0];
        $titulo = 'Antes de ir embora: você ainda tem ' . $n . ' tarefa' . ($n > 1 ? 's' : '') . ' de hoje em aberto' . $atr . '.';
        $tipo = 'aviso';
      } else {
        if ($n === 0) return null;
        $titulo = 'Suas tarefas de hoje: ' . $n . $atr;
        $tipo = $h['atrasadas'] > 0 ? 'aviso' : 'info';
      }
      return ['tipo' => $tipo, 'titulo' => $titulo, 'mais' => max(0, $n - count($h['itens'])),
        'itens' => array_map(static fn($i) => ['id' => $i['id'], 'titulo' => $i['titulo'], 'prazo' => $i['prazo'], 'atrasada' => $i['estado'] === 'atrasada', 'checklist' => $i['checklist']], $h['itens'])];
    } catch (Throwable $e) {
      error_log('[tarefas] ponto: ' . $e->getMessage());
      return null;
    }
  }
}
