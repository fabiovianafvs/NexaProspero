<?php
declare(strict_types=1);

// Layout e utilidades das telas de Rotinas e Tarefas (admin/tarefas*.php e admin/tarefa.php).
// Cada tela faz: require _bootstrap.php, _chrome.php e este arquivo; depois tf_guard().
// Mesmo visual das telas do CRM/Ponto (prefixo de CSS tf-). Sempre a empresa de login (sem F11).
require_once __DIR__ . '/../config/tarefas_module.php';
require_once __DIR__ . '/_tela_impressao.php';

if (!function_exists('tf_menu_items')) {
  /** Abas do módulo: chave => [rótulo, página, permissão, chave do menu]. */
  function tf_menu_items(): array {
    return [
      'minhas' => ['Minhas tarefas', 'tarefas.php', 'tarefas', 'tarefas'],
      'quadro' => ['Quadro da equipe', 'tarefas_quadro.php', 'tarefas_equipe', 'tarefas_quadro'],
      'rotinas' => ['Rotinas', 'tarefas_rotinas.php', 'tarefas_equipe', 'tarefas_rotinas'],
      'indicadores' => ['Indicadores', 'tarefas_indicadores.php', 'tarefas_equipe', 'tarefas_indicadores'],
      'setores' => ['Setores', 'tarefas_setores.php', 'tarefas_equipe', 'tarefas_setores'],
      'config' => ['Avisos', 'tarefas_config.php', 'tarefas_equipe', 'tarefas_config'],
    ];
  }
  function tf_perm(PDO $pdo, string $perm): bool {
    return access_is_company_master() || access_has_permission($pdo, (int)COMPANY_ID, $perm);
  }
}

if (!function_exists('tf_guard')) {
  /** Permissão da tela (qualquer uma da lista). Devolve o company_id da sessão (nunca do formulário). */
  function tf_guard(PDO $pdo, array $perms): int {
    if (defined('MULTI_COMPANY_CONTEXT_VALID') && MULTI_COMPANY_CONTEXT_VALID === true && defined('MULTI_COMPANY_CONTEXT_ID') && (int)MULTI_COMPANY_CONTEXT_ID !== (int)COMPANY_ID) {
      access_render_denied('Rotinas e Tarefas trabalha só com a empresa em que você entrou (sem o contexto F11).');
    }
    $ok = false;
    foreach ($perms as $p) if (tf_perm($pdo, $p)) { $ok = true; break; }
    if (!$ok) access_render_denied('Seu usuário não possui permissão para esta tela de Rotinas e Tarefas.');
    if (tf_user_id() <= 0) access_render_denied('Sessão inválida. Entre novamente.');
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    if (empty($_SESSION['tf_csrf'])) $_SESSION['tf_csrf'] = bin2hex(random_bytes(24));
    return (int)COMPANY_ID;
  }
}

if (!function_exists('tf_csrf')) {
  function tf_csrf(): string { return (string)($_SESSION['tf_csrf'] ?? ''); }
  function tf_csrf_field(): string { return '<input type="hidden" name="csrf" value="' . tf_h(tf_csrf()) . '">'; }
  function tf_csrf_check(): void {
    $posted = (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? '');
    if ($posted === '' || !hash_equals(tf_csrf(), $posted)) throw new RuntimeException('Sessão expirada. Atualize a página e tente novamente.');
  }
  function tf_flash(string $type, string $msg): void { $_SESSION['tf_flash'] = [$type, $msg]; }
  function tf_flash_take(): ?array { $f = $_SESSION['tf_flash'] ?? null; unset($_SESSION['tf_flash']); return is_array($f) ? $f : null; }
  function tf_redirect(string $url): void { header('Location: ' . $url); exit; }
  function tf_json(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
  }
  /** Volta só para telas do próprio módulo (evita redirecionar para fora). */
  function tf_back(string $back, string $default = 'tarefas.php'): string {
    $back = trim($back);
    return preg_match('#^(tarefas|tarefas_quadro|tarefa|tarefas_rotinas|tarefas_rotina)\.php(\?[A-Za-z0-9_=&%.\[\]+-]*)?(\#[a-z0-9_-]*)?$#', $back) ? $back : $default;
  }
  /** Ação POST com CSRF; erro volta como aviso (PRG). $fn devolve a mensagem ou [mensagem, URL]. */
  function tf_post_handle(string $back, callable $fn): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;
    try {
      tf_csrf_check();
      $res = $fn();
      if (is_array($res)) { $back = (string)($res[1] ?? $back); $res = $res[0] ?? ''; }
      if ((string)$res !== '') tf_flash('ok', (string)$res);
    } catch (Throwable $e) {
      tf_flash('err', $e instanceof RuntimeException ? $e->getMessage() : 'Não foi possível gravar: ' . $e->getMessage());
      if (!($e instanceof RuntimeException)) error_log('[tarefas] ' . $e->getMessage());
    }
    tf_redirect($back);
  }
}

if (!function_exists('tf_prio_badge')) {
  function tf_prio_badge(string $code): string {
    $p = tf_prioridades()[$code] ?? tf_prioridades()['NORMAL'];
    return '<span class="tf-prio" style="color:' . $p[1] . ';border-color:' . $p[1] . '55;background:' . $p[1] . '12">' . tf_h($p[0]) . '</span>';
  }
  /** $t (opcional) = a tarefa: rotina encerrada sozinha aparece como "Não feita". */
  function tf_status_badge(string $st, array $t = []): string {
    if ($st === 'CANCELADA' && (string)($t['origem'] ?? '') === 'ROTINA' && empty($t['cancelada_por'])) return '<span class="tf-badge r">Não feita</span>';
    $cls = ['A_FAZER' => 'n', 'FAZENDO' => '', 'CONCLUIDA' => 'g', 'CANCELADA' => 'r'][$st] ?? 'n';
    return '<span class="tf-badge ' . $cls . '">' . tf_h(tf_status_list()[$st] ?? $st) . '</span>';
  }
  /** "🔁" de rotina e "☑ 3/7" do checklist (para listas e cartões). */
  function tf_extra_html(array $t): string {
    $h = '';
    if ((string)($t['origem'] ?? '') === 'ROTINA') $h .= '<span class="tf-rot" title="Gerada por uma rotina">🔁 Rotina</span>';
    $n = (int)($t['n_itens'] ?? 0);
    if ($n > 0) {
      $pend = (int)($t['n_itens_pend'] ?? 0);
      $h .= '<span class="tf-ckc' . ($pend === 0 ? ' ok' : '') . '" title="Checklist">☑ ' . ($n - $pend) . '/' . $n . '</span>';
    }
    return $h;
  }
  function tf_prazo_html(array $t): string {
    $estado = $t['prazo_estado'] ?? (in_array((string)$t['status'], ['A_FAZER', 'FAZENDO'], true) ? tf_prazo_estado($t) : 'fechada');
    $label = tf_prazo_label($t);
    if (empty($t['prazo'])) return '<span class="tf-prazo sem">Sem prazo</span>';
    $ico = $estado === 'atrasada' ? '⚠ ' : '🗓 ';
    return '<span class="tf-prazo ' . tf_h($estado) . '" title="' . tf_h(date('d/m/Y' . (!empty($t['prazo_com_hora']) ? ' H:i' : ''), strtotime((string)$t['prazo']))) . '">' . $ico . tf_h($label) . ($estado === 'atrasada' ? ' · atrasada' : '') . '</span>';
  }
  function tf_setor_html(array $t): string {
    if (empty($t['setor_id']) || (string)($t['setor_nome'] ?? '') === '') return '';
    $c = tf_cor((string)($t['setor_cor'] ?? ''));
    return '<span class="tf-setor" style="--c:' . $c . '"><i></i>' . tf_h($t['setor_nome']) . '</span>';
  }
  function tf_initials(string $name): string {
    $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));
    if (!$parts) return '?';
    $a = mb_strtoupper(mb_substr($parts[0], 0, 1));
    $b = count($parts) > 1 ? mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1)) : '';
    return $a . $b;
  }
}

if (!function_exists('tf_start')) {
  /** Cabeçalho: menu do sistema, título, abas do módulo e aviso de migração pendente. */
  function tf_start(PDO $pdo, string $tab, string $title, string $subtitle = '', string $actionsHtml = ''): void {
    $items = tf_menu_items();
    $GLOBALS['ADMIN_LAYOUT_WIDE'] = true;
    admin_topbar($title, $items[$tab][3] ?? 'tarefas');
    ?>
<style>
.tf{--tf-line:#dbe4f0;--tf-mut:#64748b;--tf-ink:#0b1f5b;--tf-blue:#2454d6;margin:4px 0 0;color:#0f172a}
.tf *{box-sizing:border-box}.tf [hidden]{display:none!important}
.tf-hero{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;justify-content:space-between;margin:2px 0 8px}
.tf-hero h1{margin:0;font-size:22px;color:var(--tf-ink);letter-spacing:-.02em}.tf-hero p{margin:2px 0 0;color:var(--tf-mut);font-size:12.5px;max-width:820px;line-height:1.45}
.tf-actions{display:flex;gap:8px;flex-wrap:wrap}
.tf-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 10px}
.tf-tabs a{padding:6px 10px;border:1px solid var(--tf-line);border-radius:999px;background:#fff;color:#0f172a;text-decoration:none;font-weight:800;font-size:12px;white-space:nowrap}
.tf-tabs a.on{background:linear-gradient(135deg,#071b55,#2454d6);color:#fff;border-color:transparent}
.tf-card{background:#fff;border:1px solid var(--tf-line);border-radius:14px;padding:12px;box-shadow:0 6px 18px rgba(11,31,91,.05);min-width:0;margin-bottom:10px}
.tf-card h2{margin:0 0 6px;font-size:15px;color:var(--tf-ink);display:flex;align-items:center;gap:8px}.tf-card h2 .n{font-size:11.5px;background:#eef2ff;color:#1e3a8a;border-radius:999px;padding:1px 8px}
.tf-sub{margin:0 0 8px;color:var(--tf-mut);font-size:12.5px;line-height:1.45}
.tf-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:36px;padding:0 13px;border-radius:11px;border:1px solid var(--tf-line);background:#fff;color:var(--tf-ink);font-weight:850;font-size:13px;cursor:pointer;text-decoration:none;white-space:nowrap;font-family:inherit}
.tf-btn:hover{background:#f1f5ff}.tf-btn.pri{background:var(--tf-blue);border-color:var(--tf-blue);color:#fff}.tf-btn.pri:hover{background:#1d46b8}
.tf-btn.ok{background:#16a34a;border-color:#16a34a;color:#fff}.tf-btn.ok:hover{background:#15803d}.tf-btn.red{color:#b91c1c;border-color:#fecaca}.tf-btn.red:hover{background:#fef2f2}
.tf-btn.sm{min-height:30px;padding:0 10px;font-size:12px;border-radius:9px}.tf-btn:disabled{opacity:.55;cursor:default}
.tf-search{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin-bottom:10px}.tf-search .grow{flex:1 1 240px}
.tf label.f{display:grid;gap:4px;font-size:12px;font-weight:800;color:#334155;margin:0!important;min-height:0!important}
.tf input[type=text],.tf input[type=date],.tf input[type=time],.tf input[type=search],.tf select,.tf textarea{width:100%;min-height:38px;border:1px solid #cbd5e1;border-radius:10px;padding:0 10px;font:inherit;font-size:13.5px;background:#fff;color:#0f172a}
.tf input[type=search]{-webkit-appearance:none;appearance:none;height:38px}
.tf input[type=file]{display:block;width:100%;max-width:100%;font-size:12.5px;min-width:0}
.tf textarea{padding:8px 10px;min-height:80px;resize:vertical}
.tf input:focus,.tf select:focus,.tf textarea:focus{outline:2px solid rgba(36,84,214,.25);border-color:var(--tf-blue)}
.tf label.ck{display:flex!important;gap:8px;align-items:center;font-size:13px;font-weight:700;color:#0f172a;margin:0!important;min-height:0!important;cursor:pointer}
.tf label.ck input{width:17px;height:17px;flex:0 0 17px;margin:0}
.tf-table{width:100%;min-width:0!important;border-collapse:separate;border-spacing:0}
.tf-table th{background:#f8fbff;color:#334155;font-size:11px;text-align:left;padding:7px 8px;border-bottom:1px solid var(--tf-line);text-transform:uppercase;letter-spacing:.02em}
.tf-table td{padding:6px 8px;border-bottom:1px solid #edf2f8;font-size:13px;vertical-align:middle}
.tf-table .num{text-align:right;white-space:nowrap}.tf-table tr.off td{color:#94a3b8}.tf-table .act{text-align:right;white-space:nowrap}
.tf-badge{display:inline-flex;align-items:center;padding:2px 8px;border-radius:999px;font-size:11.5px;font-weight:900;border:1px solid #bfdbfe;background:#eff6ff;color:#1d4ed8;white-space:nowrap}
.tf-badge.g{border-color:#bbf7d0;background:#f0fdf4;color:#15803d}.tf-badge.r{border-color:#fecaca;background:#fef2f2;color:#b91c1c}.tf-badge.y{border-color:#fde68a;background:#fffbeb;color:#a16207}.tf-badge.n{border-color:#e2e8f0;background:#f8fafc;color:#475569}
.tf-prio{display:inline-flex;align-items:center;padding:1px 7px;border-radius:999px;font-size:11px;font-weight:900;border:1px solid;white-space:nowrap}
.tf-prazo{display:inline-flex;align-items:center;gap:2px;font-size:12px;font-weight:800;color:#334155;white-space:nowrap}
.tf-prazo.atrasada{color:#dc2626}.tf-prazo.hoje{color:#c2410c}.tf-prazo.sem,.tf-prazo.fechada{color:#94a3b8;font-weight:700}
.tf-setor{display:inline-flex;align-items:center;gap:5px;font-size:11.5px;font-weight:800;color:#334155;white-space:nowrap}.tf-setor i{width:8px;height:8px;border-radius:50%;background:var(--c)}
.tf-av{display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;border-radius:50%;background:#e0e7ff;color:#1e3a8a;font-size:10.5px;font-weight:900;flex:0 0 24px}
.tf-av.none{background:#f1f5f9;color:#94a3b8}
.tf-empty{padding:18px;text-align:center;color:var(--tf-mut);border:1px dashed #cbd5e1;border-radius:12px;font-size:13px}
.tf-msg{padding:10px 13px;border-radius:12px;font-weight:700;margin-bottom:10px;font-size:13.5px}.tf-msg.ok{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46}.tf-msg.err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}.tf-msg.warn{background:#fffbeb;border:1px solid #fde68a;color:#92400e}
.tf-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 12px}.tf-grid .s2{grid-column:1/-1}
.tf-kpis{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:8px;margin-bottom:10px}
.tf-kpi{background:#fff;border:1px solid var(--tf-line);border-radius:12px;padding:7px 12px;text-decoration:none;color:inherit;display:block}.tf-kpi small{display:block;color:var(--tf-mut);font-weight:800;font-size:11px;text-transform:uppercase;letter-spacing:.02em}.tf-kpi strong{display:block;font-size:20px;line-height:1.2;color:var(--tf-ink)}
.tf-kpi.red strong{color:#dc2626}.tf-kpi.org strong{color:#c2410c}.tf-kpi.grn strong{color:#15803d}.tf-kpi.on{outline:2px solid var(--tf-blue)}
dialog.tf-modal{border:0;border-radius:18px;padding:0;width:min(720px,96vw);max-height:92vh;box-shadow:0 30px 80px rgba(2,6,23,.35);color:#0f172a}
dialog.tf-modal::backdrop{background:rgba(15,23,42,.55)}
.tf-mh{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:12px 16px;border-bottom:1px solid #e2e8f0;position:sticky;top:0;background:#fff;z-index:2}
.tf-mh h3{margin:0;font-size:17px;color:#0b1f5b}.tf-x{border:0;background:#f1f5f9;border-radius:10px;width:34px;height:34px;font-size:19px;cursor:pointer}
.tf-mb{padding:14px 16px;overflow:auto;max-height:calc(92vh - 130px)}
.tf-mf{display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;padding:10px 16px;border-top:1px solid #e2e8f0;background:#f8fafc;position:sticky;bottom:0}
.tf-hint{color:var(--tf-mut);font-size:12px;line-height:1.4}
/* Lista de tarefas */
.tf-list{list-style:none;margin:0;padding:0;display:grid;gap:6px}
.tf-item{display:flex;gap:10px;align-items:center;padding:8px 10px;border:1px solid #e5edf7;border-left:4px solid var(--p,#2563eb);border-radius:11px;background:#fff}
.tf-item:hover{background:#f8fbff}.tf-item.done{opacity:.72}.tf-item.done .tf-tt{text-decoration:line-through;color:#64748b}
.tf-item .tf-main{flex:1 1 0;min-width:0}
.tf-tt{font-weight:850;font-size:14px;color:#0b1f5b;text-decoration:none;display:block;overflow-wrap:anywhere}.tf-tt:hover{text-decoration:underline}
.tf-meta{display:flex;flex-wrap:wrap;gap:4px 12px;align-items:center;margin-top:3px;font-size:12px;color:#64748b}
.tf-item .tf-go{display:flex;gap:6px;flex:0 0 auto;align-items:center}
.tf-item form{margin:0}
.tf-check{width:30px;height:30px;border-radius:50%;border:2px solid #94a3b8;background:#fff;cursor:pointer;flex:0 0 30px;display:inline-flex;align-items:center;justify-content:center;font-size:15px;color:transparent;padding:0}
.tf-check:hover{border-color:#16a34a;color:#16a34a}.tf-item.done .tf-check{background:#16a34a;border-color:#16a34a;color:#fff}
.tf-check.cam{color:#64748b;font-size:13px;text-decoration:none}
/* Quadro */
.tf-board{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;align-items:start}
.tf-col{background:#f6f8fc;border:1px solid var(--tf-line);border-top:4px solid var(--c,#2563eb);border-radius:14px;min-height:120px}
.tf-col-h{display:flex;align-items:center;gap:8px;padding:9px 12px;font-weight:900;color:#0b1f5b;font-size:13.5px}.tf-col-h .n{margin-left:auto;font-size:11.5px;background:#fff;border:1px solid var(--tf-line);color:#1e3a8a;border-radius:999px;padding:1px 8px}
.tf-col-b{display:grid;gap:7px;padding:0 8px 10px;min-height:60px}.tf-col.over{background:#eaf1ff;outline:2px dashed var(--tf-blue)}
.tf-tk{background:#fff;border:1px solid #e2e8f0;border-left:4px solid var(--p,#2563eb);border-radius:11px;padding:8px 10px;cursor:grab;box-shadow:0 2px 6px rgba(15,23,42,.04)}
.tf-tk:active{cursor:grabbing}.tf-tk.drag{opacity:.45}.tf-tk a.tf-tt{font-size:13.5px}
.tf-tk .tf-foot{display:flex;align-items:center;gap:8px;margin-top:6px;font-size:11.5px;color:#64748b}.tf-tk .tf-foot .r{margin-left:auto;display:flex;gap:6px;align-items:center}
/* Histórico */
.tf-tl{list-style:none;margin:0;padding:0;display:grid;gap:8px}
.tf-tl li{display:flex;gap:10px;align-items:flex-start}
.tf-tl .bx{flex:1;min-width:0;background:#f8fafc;border:1px solid #e8eef6;border-radius:12px;padding:7px 10px}
.tf-tl li.sys .bx{background:none;border:0;padding:3px 0;color:#64748b;font-size:12.5px}
.tf-tl .who{font-weight:850;font-size:12.5px;color:#0b1f5b}.tf-tl .when{font-size:11px;color:#94a3b8;margin-left:6px;font-weight:700}
.tf-tl .txt{font-size:13.5px;white-space:pre-wrap;overflow-wrap:anywhere;margin-top:2px}
.tf-tl img{display:block;max-width:min(320px,100%);max-height:240px;border-radius:10px;margin-top:6px;border:1px solid #e2e8f0}
.tf-det{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(280px,1fr);gap:10px;align-items:start}
.tf-dl{display:grid;grid-template-columns:auto 1fr;gap:6px 12px;font-size:13px;margin:0}.tf-dl dt{color:#64748b;font-weight:800}.tf-dl dd{margin:0}
.tf-desc{white-space:pre-wrap;overflow-wrap:anywhere;font-size:13.5px;line-height:1.5;margin:6px 0 0}
.tf-rot{display:inline-flex;align-items:center;gap:3px;font-size:11.5px;font-weight:800;color:#7c3aed;white-space:nowrap}
.tf-ckc{display:inline-flex;align-items:center;font-size:11.5px;font-weight:900;color:#a16207;background:#fffbeb;border:1px solid #fde68a;border-radius:999px;padding:0 7px;white-space:nowrap}.tf-ckc.ok{color:#15803d;background:#f0fdf4;border-color:#bbf7d0}
/* Checklist da tarefa */
.tf-bar{height:8px;border-radius:99px;background:#e2e8f0;overflow:hidden;margin:2px 0 10px}.tf-bar i{display:block;height:100%;background:linear-gradient(90deg,#16a34a,#22c55e);border-radius:99px;transition:width .25s}
.tf-ck{list-style:none;margin:0;padding:0;display:grid;gap:6px}
.tf-ck li{border:1px solid #e5edf7;border-radius:12px;background:#fff}
.tf-ck li.done{background:#f6fef9;border-color:#bbf7d0}
.tf-ck form{display:flex;gap:10px;align-items:center;margin:0;padding:8px 10px}
.tf-ckb{width:34px;height:34px;flex:0 0 34px;border-radius:9px;border:2px solid #94a3b8;background:#fff;color:transparent;font-size:18px;font-weight:900;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;padding:0}
.tf-ckb:hover{border-color:#16a34a;color:#86efac}.tf-ck li.done .tf-ckb{background:#16a34a;border-color:#16a34a;color:#fff}
.tf-ckb.cam{color:#475569;font-size:16px;border-style:dashed;position:relative;overflow:hidden}.tf-ckb.cam input{position:absolute;inset:0;opacity:0;cursor:pointer}
.tf-ck .tx{flex:1;min-width:0;font-size:14px;font-weight:700;color:#0f172a;overflow-wrap:anywhere}.tf-ck li.done .tx{color:#166534}
.tf-ck .tx small{display:block;font-size:11.5px;font-weight:700;color:#64748b;margin-top:1px}
.tf-ck .tx .need{color:#a16207}
.tf-ck .ph{flex:0 0 auto}.tf-ck .ph img{width:44px;height:44px;object-fit:cover;border-radius:8px;border:1px solid #e2e8f0;display:block}
.tf-ck li.busy{opacity:.6;pointer-events:none}
/* Rotinas */
.tf-days{display:flex;flex-wrap:wrap;gap:6px}.tf-days label{display:inline-flex!important;align-items:center;gap:5px;border:1px solid #cbd5e1;border-radius:10px;padding:6px 10px;font-weight:800;font-size:13px;cursor:pointer;background:#fff;margin:0!important}
.tf-days label:has(input:checked){background:#eef4ff;border-color:var(--tf-blue);color:#1e3a8a}.tf-days input{margin:0;width:15px;height:15px}
.tf-items{list-style:none;margin:0;padding:0;display:grid;gap:6px}
.tf-items li{display:flex;gap:8px;align-items:center}.tf-items li .h{cursor:grab;color:#94a3b8;font-size:16px;user-select:none;flex:0 0 auto}
.tf-items li input[type=text]{flex:1}.tf-items li .ck{white-space:nowrap;font-size:12.5px!important}
.tf-items li.drag{opacity:.4}
@media(max-width:900px){.tf-board{grid-template-columns:1fr}.tf-det{grid-template-columns:1fr}}
@media(max-width:760px){
  .tf-grid{grid-template-columns:1fr}.tf-item{flex-wrap:wrap}.tf-item .tf-go{width:100%;justify-content:flex-end}
  .tf-table.cards thead{display:none}.tf-table.cards,.tf-table.cards tbody,.tf-table.cards tr,.tf-table.cards td{display:block;width:auto}
  .tf-table.cards tr{border-bottom:1px solid #e2e8f0;padding:6px 0}.tf-table.cards td{border:0;padding:2px 6px}
  .tf-table.cards td[data-l]::before{content:attr(data-l) ': ';color:#64748b;font-weight:700;font-size:12px}.tf-table .act,.tf-table .num{text-align:left}
}
<?= nexa_tela_print_css('.tf') ?>
@media print{
.tf-hero,.tf-tabs,.tf-actions,.tf-search,.tf-btn,.tf-msg,.tf .act,.tf-go,.tf-check,dialog{display:none!important}
.tf-card{border:0!important;padding:0!important;margin:0 0 6px!important;box-shadow:none!important}.tf-card h2{font-size:9pt;border-bottom:1px solid #666;margin:2px 0}
.tf-kpis{display:flex!important;flex-wrap:wrap;gap:2px 14px;border:1px solid #999;padding:3px 6px}.tf-kpi{border:0!important;padding:0!important;display:flex;gap:4px;align-items:baseline}.tf-kpi small{font-size:7.5pt;text-transform:none}.tf-kpi strong{font-size:9pt}
.tf-item{padding:2px 4px!important;border-radius:0!important;border-width:0 0 .5px 2px!important;break-inside:avoid}.tf-tt{font-size:8.5pt!important}.tf-meta{font-size:7pt!important;margin-top:0}
.tf-board{grid-template-columns:repeat(3,minmax(0,1fr))!important;gap:4px}.tf-col{border-radius:3px!important;background:none!important}.tf-tk{padding:2px 4px!important;box-shadow:none!important;break-inside:avoid}
.tf-table th,.tf-table td{padding:2px 4px!important;font-size:7.5pt!important}
}
</style>
<div class="tf">
  <?php nexa_tela_print_head($pdo, (int)COMPANY_ID, $title); ?>
  <div class="tf-hero">
    <div><h1><?= tf_h($title) ?></h1><?php if ($subtitle !== ''): ?><p><?= tf_h($subtitle) ?></p><?php endif; ?></div>
    <div class="tf-actions"><button type="button" class="tf-btn" onclick="window.print()">🖨 Imprimir</button><?= $actionsHtml ?></div>
  </div>
  <nav class="tf-tabs">
    <?php foreach ($items as $key => [$label, $page, $perm]): if (!tf_perm($pdo, $perm)) continue; ?>
      <a class="<?= $key === $tab ? 'on' : '' ?>" href="<?= tf_h($page) ?>"><?= tf_h($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php
    if (!tf_ready($pdo)) {
      echo '<div class="tf-msg warn">Rotinas e Tarefas ainda não foi instalado no banco. O administrador da plataforma precisa aplicar a atualização "Rotinas e Tarefas v1" no Atualizador do Banco.</div></div>';
      admin_footer();
      exit;
    }
    tf_rotinas_gerar($pdo, (int)COMPANY_ID);
    $f = tf_flash_take();
    if ($f) echo '<div class="tf-msg ' . ($f[0] === 'ok' ? 'ok' : ($f[0] === 'warn' ? 'warn' : 'err')) . '">' . nl2br(tf_h($f[1])) . '</div>';
  }
}

if (!function_exists('tf_task_modal')) {
  /**
   * Formulário de tarefa (nova ou alterar) num diálogo. Envia para tarefa.php (action=save).
   * $t = tarefa para alterar (null = nova); $back = tela para voltar depois de criar.
   */
  function tf_task_modal(PDO $pdo, int $companyId, int $uid, bool $gestor, ?array $t, string $back, array $preset = []): void {
    $users = tf_users($pdo, $companyId);
    $setores = tf_setores($pdo, $companyId, true);
    $mine = tf_my_setores($pdo, $companyId, $uid);
    $id = (int)($t['id'] ?? 0);
    $resp = $t ? (int)($t['responsavel_id'] ?? 0) : (int)($preset['responsavel_id'] ?? $uid);
    $setor = $t ? (int)($t['setor_id'] ?? 0) : (int)($preset['setor_id'] ?? 0);
    $prazoTs = !empty($t['prazo']) ? strtotime((string)$t['prazo']) : false;
    ?>
<dialog class="tf-modal" id="tf-task-modal">
  <form method="post" action="tarefa.php" enctype="multipart/form-data">
    <?= tf_csrf_field() ?>
    <input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= tf_h($back) ?>">
    <?php if (!$id && (int)($preset['brain_alert_id'] ?? 0) > 0): ?><input type="hidden" name="brain_alert_id" value="<?= (int)$preset['brain_alert_id'] ?>"><?php endif; ?>
    <div class="tf-mh"><h3><?= $id ? 'Alterar tarefa #' . $id : ((int)($preset['brain_alert_id'] ?? 0) > 0 ? '🧠 Nova tarefa a partir do alerta do Brain' : 'Nova tarefa') ?></h3><button type="button" class="tf-x" onclick="this.closest('dialog').close()" aria-label="Fechar">×</button></div>
    <div class="tf-mb">
      <div class="tf-grid">
        <label class="f s2">O que precisa ser feito *<input type="text" name="titulo" maxlength="160" required value="<?= tf_h($t['titulo'] ?? ($preset['titulo'] ?? '')) ?>" placeholder="Ex.: Conferir a validade dos iogurtes da geladeira 2" autofocus></label>
        <label class="f s2">Detalhes / como fazer<textarea name="descricao" maxlength="5000" placeholder="Passo a passo, observações, onde fica…"><?= tf_h($t['descricao'] ?? ($preset['descricao'] ?? '')) ?></textarea></label>
        <label class="f">Responsável
          <select name="responsavel_id">
            <option value="0"<?= $resp === 0 ? ' selected' : '' ?>><?= $setores ? '— Ninguém (fica para o setor) —' : '— Eu mesmo —' ?></option>
            <?php foreach ($users as $u => $nome): if (!$gestor && $u !== $uid) continue; ?>
              <option value="<?= (int)$u ?>"<?= $u === $resp ? ' selected' : '' ?>><?= tf_h($nome) ?><?= $u === $uid ? ' (eu)' : '' ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="f">Setor
          <select name="setor_id">
            <option value="0">— Sem setor —</option>
            <?php foreach ($setores as $sid => $s): ?>
              <option value="<?= (int)$sid ?>"<?= $sid === $setor ? ' selected' : '' ?><?= (!$gestor && !in_array($sid, $mine, true)) ? ' data-other="1"' : '' ?>><?= tf_h($s['nome']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="f">Prazo (dia)<input type="date" name="prazo_data" value="<?= $prazoTs ? date('Y-m-d', $prazoTs) : tf_h($preset['prazo_data'] ?? '') ?>"></label>
        <label class="f">Hora (opcional)<input type="time" name="prazo_hora" value="<?= ($prazoTs && !empty($t['prazo_com_hora'])) ? date('H:i', $prazoTs) : '' ?>"></label>
        <label class="f">Prioridade
          <select name="prioridade">
            <?php $pr = (string)($t['prioridade'] ?? ($preset['prioridade'] ?? 'NORMAL')); foreach (tf_prioridades() as $code => [$lb]): ?>
              <option value="<?= tf_h($code) ?>"<?= $code === $pr ? ' selected' : '' ?>><?= tf_h($lb) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <div class="f" style="display:flex;align-items:flex-end"><label class="ck"><input type="checkbox" name="exige_foto" value="1"<?= !empty($t['exige_foto']) ? ' checked' : '' ?>> Exigir foto para concluir</label></div>
        <?php if (tf_v2_ready($pdo)): ?>
          <label class="f s2">Checklist (opcional — um item por linha)
            <textarea name="checklist" rows="4" placeholder="Ex.:&#10;Conferir o corredor A&#10;Conferir o corredor B&#10;Separar os vencidos (foto)"><?= tf_h($id ? tf_itens_text(tf_itens($pdo, $companyId, $id)) : '') ?></textarea>
            <span class="tf-hint" style="font-weight:600">Para exigir foto num item, termine a linha com <b>(foto)</b>. A tarefa só é concluída com todos os itens marcados.</span>
          </label>
        <?php endif; ?>
      </div>
      <?php if (!$gestor): ?><p class="tf-hint" style="margin:10px 0 0">Você pode criar tarefas para você mesmo ou para um setor de que participa. Para passar tarefas para outras pessoas, peça ao gestor a permissão "Tarefas da equipe".</p><?php endif; ?>
      <?php if (!$setores && $gestor): ?><p class="tf-hint" style="margin:10px 0 0">Dica: cadastre setores (ex.: Caixa, Estoque, Cozinha) na aba Setores para passar tarefas para um time inteiro.</p><?php endif; ?>
    </div>
    <div class="tf-mf"><button type="button" class="tf-btn" onclick="this.closest('dialog').close()">Cancelar</button><button type="submit" class="tf-btn pri"><?= $id ? 'Salvar alterações' : 'Criar tarefa' ?></button></div>
  </form>
</dialog>
    <?php
  }
}

if (!function_exists('tf_end')) {
  function tf_end(): void {
    nexa_tela_print_foot();
    ?>
</div>
<script>
(function(){
  window.tfOpen=function(id){const d=document.getElementById(id);if(!d)return;if(!d.open)d.showModal();const f=d.querySelector('[autofocus],input:not([type=hidden]):not([disabled]),select');if(f)setTimeout(()=>f.focus(),30);};
  document.addEventListener('submit',e=>{const f=e.target;if(f.dataset.confirm&&!confirm(f.dataset.confirm)){e.preventDefault();return;}const b=f.querySelector('button[type=submit]:not([data-keep])');if(b)setTimeout(()=>{b.disabled=true;},0);});
})();
</script>
<?php
    admin_footer();
  }
}
