<?php
declare(strict_types=1);

// Rotinas e Tarefas — V3: quadrinho "Minhas tarefas de hoje" fora das telas do módulo.
//  - tf_widget_home(): na tela de início (admin/area_trabalho.php), com a linha da equipe para o gestor;
//  - tf_widget_ponto(): no Bater Ponto (admin/ponto_bater.php), no visual do app do ponto.
// Só aparece com o módulo ligado, a migração aplicada e a permissão tarefas/tarefas_equipe.
// Sempre a empresa de login (some no contexto F11 de outra empresa). Erro = não mostra nada.
require_once __DIR__ . '/../config/tarefas_module.php';

if (!function_exists('tf_widget_context')) {
  /** [pode, gestor] do usuário logado na empresa da sessão. */
  function tf_widget_context(PDO $pdo, int $companyId): array {
    if (defined('MULTI_COMPANY_CONTEXT_VALID') && MULTI_COMPANY_CONTEXT_VALID === true && defined('MULTI_COMPANY_CONTEXT_ID') && (int)MULTI_COMPANY_CONTEXT_ID !== $companyId) return [false, false];
    if (!tf_ready($pdo)) return [false, false];
    $master = function_exists('access_is_company_master') && access_is_company_master();
    if ($master) {
      if (function_exists('saas_company_has_module') && !saas_company_has_module($pdo, $companyId, 'rotinas_tarefas')) return [false, false];
      return [true, true];
    }
    if (!function_exists('access_has_permission')) return [false, false];
    $gestor = access_has_permission($pdo, $companyId, 'tarefas_equipe');
    return [$gestor || access_has_permission($pdo, $companyId, 'tarefas'), $gestor];
  }

  function tf_widget_item_html(array $i, string $base = ''): string {
    $meta = '<span class="p' . ($i['estado'] === 'atrasada' ? ' late' : '') . '">' . ($i['estado'] === 'atrasada' ? '⚠ ' : '') . tf_h($i['prazo']) . '</span>';
    if ($i['rotina']) $meta .= '<span title="Rotina">🔁</span>';
    if ($i['checklist'] !== '') $meta .= '<span title="Checklist">☑ ' . tf_h($i['checklist']) . '</span>';
    if ($i['fazendo']) $meta .= '<span class="doing">fazendo</span>';
    return '<li><a href="' . tf_h($base . 'tarefa.php?id=' . (int)$i['id']) . '"><span class="t">' . tf_h($i['titulo']) . '</span><span class="m">' . $meta . '</span></a></li>';
  }
}

if (!function_exists('tf_widget_home')) {
  function tf_widget_home(PDO $pdo, int $companyId, int $userId): string {
    try {
      [$pode, $gestor] = tf_widget_context($pdo, $companyId);
      if (!$pode || $userId <= 0) return '';
      $h = tf_hoje($pdo, $companyId, $userId, 4);
      $eq = $gestor ? tf_equipe_hoje($pdo, $companyId) : null;
      ob_start(); ?>
<style>
.tfw{background:rgba(255,255,255,.97);border:1px solid #d9e4f5;border-radius:14px;box-shadow:0 7px 22px #061f3b1f;padding:10px 12px;width:min(390px,100%);text-align:left;color:#0f172a;font:600 13px/1.4 Inter,Segoe UI,Arial,sans-serif}
.tfw-h{display:flex;align-items:center;gap:8px;margin:0 0 6px}.tfw-h b{font-size:14px;color:#0b1f5b}.tfw-h a{margin-left:auto;font-size:12px;font-weight:800;color:#1d4ed8;text-decoration:none;white-space:nowrap}
.tfw-chips{display:flex;flex-wrap:wrap;gap:5px;margin-bottom:6px}.tfw-chips span{font-size:11.5px;font-weight:900;border-radius:999px;padding:1px 8px;border:1px solid}
.tfw-chips .r{color:#b91c1c;background:#fef2f2;border-color:#fecaca}.tfw-chips .o{color:#c2410c;background:#fff7ed;border-color:#fed7aa}.tfw-chips .g{color:#15803d;background:#f0fdf4;border-color:#bbf7d0}.tfw-chips .n{color:#475569;background:#f8fafc;border-color:#e2e8f0}
.tfw ul{list-style:none;margin:0;padding:0;display:grid;gap:4px}
.tfw li a{display:flex;gap:8px;align-items:center;justify-content:space-between;text-decoration:none;color:inherit;padding:5px 7px;border-radius:9px;background:#f8fbff;border:1px solid #e8eef8}
.tfw li a:hover{background:#eef4ff}.tfw .t{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:800;color:#0b1f5b}
.tfw .m{display:flex;gap:6px;align-items:center;flex:0 0 auto;font-size:11.5px;color:#64748b;font-weight:800}.tfw .m .late{color:#dc2626}.tfw .m .doing{color:#2563eb}
.tfw-eq{margin-top:7px;padding-top:6px;border-top:1px dashed #d9e4f5;font-size:12px;color:#334155}.tfw-eq a{color:#1d4ed8;font-weight:800;text-decoration:none}
@media(max-width:650px){.tfw{width:100%;font-size:12px}}
</style>
<div class="tfw" role="region" aria-label="Minhas tarefas de hoje">
  <div class="tfw-h"><b>📋 Minhas tarefas de hoje</b><a href="tarefas.php">Ver todas →</a></div>
  <div class="tfw-chips">
    <?php if ($h['pendentes'] === 0): ?><span class="g">Nada pendente para hoje 🎉</span><?php endif; ?>
    <?php if ($h['atrasadas'] > 0): ?><span class="r"><?= (int)$h['atrasadas'] ?> atrasada<?= $h['atrasadas'] > 1 ? 's' : '' ?></span><?php endif; ?>
    <?php if ($h['hoje'] > 0): ?><span class="o"><?= (int)$h['hoje'] ?> para hoje</span><?php endif; ?>
    <?php if ($h['proximas'] + $h['sem_prazo'] > 0): ?><span class="n"><?= (int)($h['proximas'] + $h['sem_prazo']) ?> para depois</span><?php endif; ?>
  </div>
  <?php if ($h['itens']): ?><ul><?php foreach ($h['itens'] as $i) echo tf_widget_item_html($i); ?></ul><?php endif; ?>
  <?php if ($h['pendentes'] > count($h['itens'])): ?><div class="tfw-eq" style="border:0;margin-top:4px;padding:0">e mais <?= (int)($h['pendentes'] - count($h['itens'])) ?>… <a href="tarefas.php">ver todas</a></div><?php endif; ?>
  <?php if ($eq): ?>
    <div class="tfw-eq">👥 Equipe:
      <?php if ($eq['rotinas_total'] > 0): ?><a href="tarefas_quadro.php?origem=rotina&amp;prazo=hoje">rotinas de hoje <?= (int)$eq['rotinas_feitas'] ?>/<?= (int)$eq['rotinas_total'] ?> feitas</a> · <?php endif; ?>
      <a href="tarefas_quadro.php?prazo=atrasadas"<?= $eq['atrasadas'] > 0 ? ' style="color:#dc2626"' : '' ?>><?= (int)$eq['atrasadas'] ?> atrasada<?= $eq['atrasadas'] === 1 ? '' : 's' ?></a>
      <?php if ($eq['sem_responsavel'] > 0): ?> · <a href="tarefas_quadro.php?responsavel=sem"><?= (int)$eq['sem_responsavel'] ?> sem responsável</a><?php endif; ?>
    </div>
  <?php endif; ?>
</div>
<?php
      return (string)ob_get_clean();
    } catch (Throwable $e) {
      if (ob_get_level() > 0) @ob_end_clean();
      error_log('[tarefas] início: ' . $e->getMessage());
      return '';
    }
  }
}

if (!function_exists('tf_brain_botoes')) {
  /**
   * V4: nas telas do Nexa Brain, devolve o mapa [alert_id => link HTML] "📋 Criar tarefa" (ou "📋 Tarefa #N"
   * quando já existe). [] quando a empresa/usuário não usa Rotinas e Tarefas.
   */
  function tf_brain_botoes(PDO $pdo, int $companyId, array $alerts): array {
    try {
      [$pode] = tf_widget_context($pdo, $companyId);
      if (!$pode || !$alerts) return [];
      $ids = array_map(static fn($a) => (int)($a['id'] ?? 0), $alerts);
      $map = tf_brain_tarefas($pdo, $companyId, $ids);
      $out = [];
      foreach ($ids as $aid) {
        if ($aid <= 0) continue;
        if (isset($map[$aid])) {
          $t = $map[$aid];
          $out[$aid] = '<a href="tarefa.php?id=' . (int)$t['id'] . '" title="Tarefa criada a partir deste alerta">📋 Tarefa #' . (int)$t['id'] . ' · ' . tf_h(tf_status_list()[$t['status']] ?? $t['status']) . '</a>';
        } else {
          $out[$aid] = '<a href="tarefas.php?brain=' . $aid . '" title="Passar este alerta como tarefa para alguém da equipe">📋 Criar tarefa</a>';
        }
      }
      return $out;
    } catch (Throwable $e) {
      error_log('[tarefas] brain botões: ' . $e->getMessage());
      return [];
    }
  }
}

if (!function_exists('tf_widget_ponto')) {
  /** Cartão do Bater Ponto (classes do app do ponto, pa-*). Só com a opção integrada ligada no Ponto. */
  function tf_widget_ponto(PDO $pdo, int $companyId, int $userId): string {
    try {
      if (!tf_ponto_integrado($pdo, $companyId)) return '';
      [$pode] = tf_widget_context($pdo, $companyId);
      if (!$pode || $userId <= 0) return '';
      $h = tf_hoje($pdo, $companyId, $userId, 6);
      $html = '<section class="pa-card"><h2 class="pa-h2">📋 Minhas tarefas de hoje';
      if ($h['atrasadas'] > 0) $html .= ' <span class="pa-badge r">' . (int)$h['atrasadas'] . ' atrasada' . ($h['atrasadas'] > 1 ? 's' : '') . '</span>';
      $html .= '</h2>';
      if (!$h['itens']) {
        $html .= '<p class="pa-empty">Nada pendente para hoje. 🎉</p>';
      } else {
        $html .= '<div class="pa-tf"><ul>';
        foreach ($h['itens'] as $i) $html .= tf_widget_item_html($i);
        $html .= '</ul>' . ($h['pendentes'] > count($h['itens']) ? '<p class="pa-hint" style="margin:6px 0 0">e mais ' . (int)($h['pendentes'] - count($h['itens'])) . '…</p>' : '') . '</div>';
      }
      $html .= '<div class="pa-row" style="margin-top:10px"><a class="pa-btn" href="tarefas.php">Abrir minhas tarefas</a></div></section>';
      return $html;
    } catch (Throwable $e) {
      error_log('[tarefas] ponto: ' . $e->getMessage());
      return '';
    }
  }
}
