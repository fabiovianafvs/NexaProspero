<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/os_module.php';
require_once __DIR__ . '/_os_ui.php';
require_once __DIR__ . '/../config/grid_preferences.php';
require_once __DIR__ . '/../config/mobile_list.php';
$osMobile = nexa_ml_is_mobile();

$pdo=os_db(); $companyId=os_company_id(); os_require_enabled($pdo,$companyId); os_ensure_defaults($pdo,$companyId);
$photoCleanupCount=0;
try{
    $photoCleanupCount=os_vehicle_damage_cleanup_expired_photos($pdo,$companyId,48,250);
    os_vehicle_damage_cleanup_tmp_photos($companyId,72);
}catch(Throwable $cleanupError){error_log('[Nexa O.S.] Limpeza de fotos de avarias: '.$cleanupError->getMessage());}
$q=trim(isset($_GET['q'])?$_GET['q']:'');
// Status e Faturamento aceitam vários valores (status_id[] / billing_status[]); o formato antigo de um valor só continua valendo.
$statusIds=array_values(array_unique(array_filter(array_map('intval',(array)($_GET['status_id']??array())),function($v){return $v>0;})));
$billingOptions=array('PENDENTE'=>'Pendente','ENVIADA_PDV'=>'Fluxo anterior / PDV','FATURADA'=>'Faturada','CANCELADA'=>'Cancelada');
$billingList=array_values(array_unique(array_filter(array_map(function($v){return strtoupper(trim((string)$v));},(array)($_GET['billing_status']??array())),function($v)use($billingOptions){return isset($billingOptions[$v]);})));
$statusId=count($statusIds)===1?$statusIds[0]:0;
$billing=count($billingList)===1?$billingList[0]:'';
$dateFrom=trim(isset($_GET['date_from'])?$_GET['date_from']:'');
$dateTo=trim(isset($_GET['date_to'])?$_GET['date_to']:'');
$type=trim(isset($_GET['item_type'])?strtoupper($_GET['item_type']):'');
$where=array('o.company_id=?'); $params=array($companyId);
if($statusIds){$where[]='o.status_id IN ('.implode(',',array_fill(0,count($statusIds),'?')).')';foreach($statusIds as $v)$params[]=$v;}
if($billingList){$where[]='o.billing_status IN ('.implode(',',array_fill(0,count($billingList),'?')).')';foreach($billingList as $v)$params[]=$v;}
if($dateFrom!==''){$where[]='DATE(o.opened_at)>=?';$params[]=$dateFrom;}
if($dateTo!==''){$where[]='DATE(o.opened_at)<=?';$params[]=$dateTo;}
if($type==='PRODUTO' || $type==='SERVICO'){$where[]='EXISTS (SELECT 1 FROM os_order_items oi WHERE oi.company_id=o.company_id AND oi.order_id=o.id AND oi.item_type=?)';$params[]=$type;}
if($q!==''){
    $tokens=preg_split('/\s+/u',$q); foreach($tokens as $t){ if($t==='')continue; $where[]="(CAST(o.os_number AS CHAR) LIKE ? OR o.person_name_snapshot LIKE ? OR o.person_document_snapshot LIKE ? OR o.contact_name LIKE ? OR o.contact_phone LIKE ? OR o.reported_problem LIKE ? OR EXISTS (SELECT 1 FROM os_order_field_values fv JOIN os_custom_fields cf ON cf.id=fv.field_id AND cf.company_id=fv.company_id WHERE fv.company_id=o.company_id AND fv.order_id=o.id AND (fv.value_text LIKE ? OR cf.label LIKE ?)))"; for($i=0;$i<8;$i++)$params[]=nexa_search_like($t); }
}
$sql="SELECT o.*,s.name status_name,s.color status_color,
        (SELECT COUNT(*) FROM os_order_items x WHERE x.company_id=o.company_id AND x.order_id=o.id) item_count
      FROM os_orders o LEFT JOIN os_statuses s ON s.id=o.status_id AND s.company_id=o.company_id
      WHERE ".implode(' AND ',$where)." ORDER BY o.opened_at DESC,o.id DESC LIMIT 500";
$stmt=$pdo->prepare($sql);$stmt->execute($params);$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
$stmt=$pdo->prepare("SELECT id,name,color FROM os_statuses WHERE company_id=? AND active=1 ORDER BY sort_order,id");$stmt->execute(array($companyId));$statuses=$stmt->fetchAll(PDO::FETCH_ASSOC);

// Dados específicos da atividade (campos personalizados) como colunas opcionais do grid:
// começam escondidas; o usuário liga em "Colunas" (fica salvo por usuário).
$osCf=array();$osCfVals=array();
if(!$osMobile && $rows){
  try{
    $st=$pdo->prepare("SELECT id,label,input_type FROM os_custom_fields WHERE company_id=? AND active=1 AND input_type<>'password' ORDER BY sort_order,id");$st->execute(array($companyId));$osCf=$st->fetchAll(PDO::FETCH_ASSOC);
    if($osCf){
      $optLabels=array();$st=$pdo->prepare("SELECT field_id,option_value,label FROM os_custom_field_options WHERE company_id=?");$st->execute(array($companyId));foreach($st->fetchAll(PDO::FETCH_ASSOC) as $op)$optLabels[$op['field_id'].'|'.$op['option_value']]=$op['label'];
      $types=array();foreach($osCf as $f)$types[(int)$f['id']]=(string)$f['input_type'];
      $ids=array_map(static fn($r)=>(int)$r['id'],$rows);
      $st=$pdo->prepare("SELECT order_id,field_id,value_text FROM os_order_field_values WHERE company_id=? AND order_id IN (".implode(',',array_fill(0,count($ids),'?')).")");$st->execute(array_merge(array($companyId),$ids));
      foreach($st->fetchAll(PDO::FETCH_ASSOC) as $v){$fid=(int)$v['field_id'];if(!isset($types[$fid]))continue;$val=(string)$v['value_text'];
        if($types[$fid]==='checkbox')$val=$val==='1'?'Sim':($val==='0'?'Não':'');elseif(isset($optLabels[$fid.'|'.$val]))$val=$optLabels[$fid.'|'.$val];
        $osCfVals[(int)$v['order_id']][$fid]=$val;}
    }
  }catch(Throwable $e){$osCf=array();$osCfVals=array();}
}
$sumP=0;$sumS=0;$sumG=0;foreach($rows as $r){$sumP+=(float)$r['total_products'];$sumS+=(float)$r['total_services'];$sumG+=(float)$r['total_general'];}
if (!$osMobile) $GLOBALS['ADMIN_LAYOUT_WIDE'] = true; // usa toda a largura no computador
os_page_start('Monitor de O.S.','monitor');
echo nexa_ml_redirect_script();
if ($osMobile) {
  echo nexa_ml_assets();
  $billingLabels = ['PENDENTE' => 'Pendente', 'ENVIADA_PDV' => 'Fluxo anterior / PDV', 'FATURADA' => 'Faturada', 'CANCELADA' => 'Cancelada'];
  $osData = [];
  foreach ($rows as $r) {
    $b = (string)$r['billing_status'];
    $act = [];
    if ($b === 'PENDENTE' && (float)$r['total_general'] > 0) $act = ['Faturar', 'os_faturar.php?id=' . (int)$r['id']];
    elseif ($b === 'FATURADA') $act = ['Fiscal', 'os_faturar.php?id=' . (int)$r['id']];
    elseif ($b === 'ENVIADA_PDV') $act = ['Regularizar', 'os_faturar.php?id=' . (int)$r['id']];
    $osData[] = [
      'i' => (int)$r['id'],
      'no' => str_pad((string)$r['os_number'], 6, '0', STR_PAD_LEFT),
      'dt' => date('d/m/Y H:i', strtotime((string)$r['opened_at'])),
      'ds' => (string)$r['opened_at'],
      'cl' => (string)($r['person_name_snapshot'] ?: 'Sem cliente'),
      'doc' => (string)($r['person_document_snapshot'] ?? ''),
      'ct' => trim((string)($r['contact_name'] ?? '')),
      'tel' => trim((string)($r['contact_phone'] ?? '')),
      'pb' => trim((string)($r['reported_problem'] ?? '')),
      'st' => (string)($r['status_name'] ?: 'Sem status'),
      'co' => os_ui_hex_color($r['status_color'] ?? null, '#64748B'),
      'bi' => $billingLabels[$b] ?? $b,
      'bk' => $b === 'FATURADA' ? 'ok' : ($b === 'CANCELADA' ? 'warn' : ($b === 'ENVIADA_PDV' ? 'warn' : 'wait')),
      'it' => (int)$r['item_count'],
      'tp' => (float)$r['total_products'],
      'ts' => (float)$r['total_services'],
      't' => (float)$r['total_general'],
      'al' => $act[0] ?? '', 'au' => $act[1] ?? '',
    ];
  }
  $osActive = ($statusIds ? 1 : 0) + ($billingList ? 1 : 0) + ($type !== '' ? 1 : 0) + ($dateFrom !== '' || $dateTo !== '' ? 1 : 0);
  $statusOptions = [];
  foreach ($statuses as $s) $statusOptions[(string)(int)$s['id']] = (string)$s['name'];
  ?>
  <div class="rm-app is-results" id="rmApp">
    <div class="rm-head"><div><h1>Monitor de O.S.</h1></div><a class="rm-new" href="os_editar.php">+ Nova</a></div>
    <?php if (isset($_GET['ok'])): ?><div class="rm-ok"><?= os_e($_GET['ok']) ?></div><?php endif; ?>
    <form method="get" autocomplete="off">
      <input type="hidden" name="m" value="1">
      <div class="rm-search">
        <span aria-hidden="true">🔍</span>
        <input type="search" name="q" value="<?= os_e($q) ?>" placeholder="Nº O.S., cliente, documento ou problema" enterkeyhint="search">
        <button type="button" class="rm-x" aria-label="Limpar pesquisa"<?= $q === '' ? ' hidden' : '' ?>>×</button>
        <button type="submit" class="rm-go">Buscar</button>
      </div>
      <div class="rm-sheet">
        <div class="rm-sheet-top"><strong>Filtros</strong><button type="button" data-rm-close>Fechar</button></div>
        <div class="rm-group"><b>Status</b><?= nexa_ml_chips('status_id[]', $statusOptions, array_map('strval', $statusIds), true) ?></div>
        <div class="rm-group"><b>Faturamento</b><?= nexa_ml_chips('billing_status[]', $billingLabels, $billingList, true) ?></div>
        <div class="rm-group"><b>Contém</b><?= nexa_ml_chips('item_type', ['' => 'Produtos/serviços', 'PRODUTO' => 'Produto', 'SERVICO' => 'Serviço'], $type) ?></div>
        <div class="rm-group"><b>Abertura</b>
          <?= nexa_ml_date_presets('date_from', 'date_to', true) ?>
          <div class="rm-dates">
            <label>De<input type="date" name="date_from" value="<?= os_e($dateFrom) ?>"></label>
            <label>Até<input type="date" name="date_to" value="<?= os_e($dateTo) ?>"></label>
          </div>
        </div>
        <div class="rm-actions">
          <a class="rm-btn" href="os_monitor.php?m=1">Limpar</a>
          <button class="rm-btn pri" type="submit">Filtrar</button>
        </div>
      </div>
    </form>
    <div class="rm-totals">
      <div class="rm-kpis">
        <div class="rm-kpi"><small>O.S.</small><strong><?= count($rows) ?></strong></div>
        <div class="rm-kpi"><small>Produtos</small><strong><?= os_money($sumP) ?></strong></div>
        <div class="rm-kpi"><small>Serviços</small><strong><?= os_money($sumS) ?></strong></div>
        <div class="rm-kpi"><small>Total geral</small><strong><?= os_money($sumG) ?></strong></div>
      </div>
    </div>
    <?php if (count($rows) >= 500): ?><div class="rm-alert">Mostrando as 500 O.S. mais recentes. Use os filtros para reduzir a lista.</div><?php endif; ?>
    <div class="rm-toolbar">
      <span class="rm-tl"><button type="button" class="rm-totbtn" id="rmTotBtn" aria-expanded="false">📊 Ver totais</button><span><?= count($rows) ?> O.S.</span></span>
      <select id="rmSort" aria-label="Ordenar">
        <option value="">Mais recentes</option>
        <option value="antigas">Mais antigas</option>
        <option value="cliente">Cliente (A–Z)</option>
        <option value="total_desc">Maior total</option>
      </select>
    </div>
    <div class="rm-list" id="rmList"></div>
    <div id="rmMore" style="height:1px"></div>
    <div class="rm-bar">
      <button type="button" class="rm-btn pri" id="rmOpenFilters">Filtros<?= $osActive ? '<i>' . $osActive . '</i>' : '' ?></button>
      <a class="rm-btn" href="os_editar.php">+ Nova O.S.</a>
    </div>
    <div class="rm-backdrop" data-rm-close></div>
    <?= nexa_ml_json($osData) ?>
  </div>
  <script>
  NexaMobileList.list({
    empty:'Nenhuma O.S. encontrada.<br>Toque em <b>Filtros</b> para mudar a pesquisa.',
    sorts:{
      antigas:function(a,b){return a.ds<b.ds?-1:(a.ds>b.ds?1:0);},
      cliente:function(a,b,h){return h.cmp(a.cl,b.cl);},
      total_desc:function(a,b){return b.t-a.t;}
    },
    card:function(r,h){
      var det=h.item('Documento',r.doc)+h.item('Contato',r.ct)+h.item('Telefone',r.tel)+h.item('Itens',String(r.it))
        +h.item('Produtos',h.money(r.tp))+h.item('Serviços',h.money(r.ts))+h.item('Problema relatado',r.pb,'full');
      var btns='<a class="pri" href="os_editar.php?id='+(+r.i)+'">Abrir</a><a href="os_imprimir.php?id='+(+r.i)+'">🖨️ Imprimir</a>';
      if(r.au) btns+='<a href="'+h.esc(r.au)+'">'+h.esc(r.al)+'</a>';
      return '<article class="rm-card" style="--c:'+h.esc(r.co)+'">'
        +'<div class="rm-main"><div class="rm-info"><strong>'+h.esc(r.cl)+'</strong><small>#'+h.esc(r.no)+' · '+h.esc(r.dt)+'</small>'
        +(r.pb?'<div class="rm-line">'+h.esc(r.pb)+'</div>':'')+'</div>'
        +'<div class="rm-side"><b>'+h.money(r.t)+'</b><span class="rm-status">'+h.esc(r.st)+'</span></div></div>'
        +'<div class="rm-tags"><span class="'+h.esc(r.bk)+'">'+h.esc(r.bi)+'</span><span>'+(+r.it)+' item(ns)</span></div>'
        +'<div class="rm-more"><dl class="rm-dl">'+det+'</dl><div class="rm-cardbtns">'+btns+'</div></div>'
        +'</article>';
    }
  });
  </script>
  <?php
  os_page_end();
  exit;
}
// Computador: tela mais compacta (filtros e botões numa linha, linhas do grid mais baixas, ações alinhadas).
echo '<style>@media(min-width:761px){'
 .'.os-mon-page .os-title-row{margin-bottom:8px}.os-mon-page .os-title-row h1{font-size:22px}.os-mon-page .os-title-row .btn{min-height:36px}'
 .'.os-mon-page .card{margin-bottom:10px;padding:4px 6px!important}.os-mon-page .card-head{padding:9px 14px}.os-mon-page .card-body{padding:10px 14px}'
 .'.os-module .filter-grid.os-mon-filters{gap:8px 10px}.os-mon-filters label{margin-bottom:3px}'
 .'.os-mon-grid-card{position:relative}.os-mon-grid-card .card-body{padding:8px 10px}.os-mon-grid-card .ntg-auto-bar{position:absolute;top:5px;right:14px;margin:0;z-index:5}'
 .'.os-module .os-monitor-table td{padding-top:5px;padding-bottom:5px}.os-module .os-monitor-table th{padding-top:7px;padding-bottom:7px}'
 .'.os-module .os-monitor-table .os-row-actions{display:flex;align-items:center;justify-content:flex-end;gap:4px;flex-wrap:nowrap}'
 .'.os-module .os-monitor-table .os-row-actions .ntg-mini{height:32px!important;min-height:32px!important;padding:0 10px!important;margin:0!important}'
 .'}.os-ms{position:relative}.os-ms>summary{list-style:none;display:flex;align-items:center;justify-content:space-between;gap:8px;min-height:40px;border:1px solid #9eacbc;border-radius:12px;padding:8px 10px;background:#fff;color:#172033;font-size:14px;cursor:pointer;white-space:nowrap;overflow:hidden}'
 .'.os-ms>summary::-webkit-details-marker{display:none}.os-ms-text{overflow:hidden;text-overflow:ellipsis}'
 .'.os-ms-panel{position:absolute;z-index:60;top:calc(100% + 4px);left:0;min-width:100%;width:max-content;max-width:320px;max-height:320px;overflow:auto;background:#fff;border:1px solid #cbd5e1;border-radius:12px;box-shadow:0 14px 38px #0f172a2b;padding:8px}'
 .'.os-ms-panel label{display:flex;gap:8px;align-items:center;padding:5px 2px;margin:0;font-size:13px;font-weight:700;color:#27364a;cursor:pointer}'
 .'.os-module .os-ms-panel input[type=checkbox]{width:auto;min-height:0;height:auto;margin:0;padding:0}'
 .'.os-ms-tools{display:flex;gap:6px;justify-content:space-between;align-items:center;border-bottom:1px solid #e2e8f0;padding-bottom:6px;margin-bottom:4px}'
 .'.os-ms-clear{border:1px solid #cbd5e1;background:#f8fafc;border-radius:8px;padding:3px 9px;font-size:12px;font-weight:800;cursor:pointer}'
 .'@media(min-width:1300px){.os-module .filter-grid.os-mon-filters{grid-template-columns:minmax(220px,2fr) repeat(5,minmax(112px,1fr)) auto}.os-mon-filters .filter-actions{grid-column:auto;flex-wrap:nowrap;min-height:40px}.os-mon-filters .filter-count{white-space:nowrap}}</style>';
echo '<div class="os-mon-page">';
echo '<div class="os-title-row"><h1>Monitor de O.S.</h1><div class="spacer"></div><a class="btn btn-primary" href="os_editar.php">+ Nova O.S.</a></div>';
if(isset($_GET['ok']))echo '<div class="alert alert-ok">'.os_e($_GET['ok']).'</div>';
if($photoCleanupCount>0)echo '<div class="alert alert-ok">'.(int)$photoCleanupCount.' foto(s) de avaria de O.S. concluída(s) há mais de 48 horas foram removidas automaticamente. As marcações e observações foram preservadas.</div>';
echo '<div class="card" style="overflow:visible;position:relative;z-index:60"><div class="card-head">Filtros</div><div class="card-body"><form method="get"><div class="filter-grid os-mon-filters">';
echo '<div class="filter-search"><label>Pesquisar</label><input name="q" value="'.os_e($q).'" placeholder="Nº O.S., cliente, documento, problema ou campo personalizado"></div>';
// Caixa com vários itens marcáveis (igual às Categorias do cadastro de produtos).
$osMulti=function($name,$label,$options,$selected,$plural){
  $sel=array_map('strval',$selected);
  $names=array();foreach($options as $k=>$v){if(in_array((string)$k,$sel,true))$names[]=$v;}
  $text=!$names?'Todos':(count($names)===1?$names[0]:count($names).' '.$plural);
  $h='<div><label>'.os_e($label).'</label><details class="os-ms" data-plural="'.os_e($plural).'"><summary><span class="os-ms-text">'.os_e($text).'</span><span>▾</span></summary><div class="os-ms-panel">'
    .'<div class="os-ms-tools"><span class="muted small">Nenhum marcado = todos</span><button type="button" class="os-ms-clear">Limpar</button></div>';
  foreach($options as $k=>$v)$h.='<label><input type="checkbox" name="'.os_e($name).'[]" value="'.os_e((string)$k).'"'.(in_array((string)$k,$sel,true)?' checked':'').'><span>'.os_e($v).'</span></label>';
  return $h.'</div></details></div>';
};
$statusOpts=array();foreach($statuses as $s)$statusOpts[(string)(int)$s['id']]=(string)$s['name'];
echo $osMulti('status_id','Status',$statusOpts,$statusIds,'status');
echo $osMulti('billing_status','Faturamento',$billingOptions,$billingList,'situações');
echo '<div><label>Contém</label><select name="item_type"><option value="">Produtos/serviços</option><option value="PRODUTO" '.($type==='PRODUTO'?'selected':'').'>Produto</option><option value="SERVICO" '.($type==='SERVICO'?'selected':'').'>Serviço</option></select></div>';
echo '<div><label>Data inicial</label><input type="date" name="date_from" value="'.os_e($dateFrom).'"></div><div><label>Data final</label><input type="date" name="date_to" value="'.os_e($dateTo).'"></div>';
echo '<div class="filter-actions"><button class="btn btn-primary" type="submit">Filtrar</button><a class="btn btn-secondary" href="os_monitor.php">Limpar</a><span class="muted small filter-count">'.count($rows).' O.S. encontrada(s)</span></div></div></form></div></div>';
echo '<style>.os-monitor-kpis .total-box{padding:8px 14px;border-radius:14px;display:flex;align-items:baseline;justify-content:space-between;gap:10px;flex-wrap:wrap}.os-monitor-kpis .total-box span{font-size:12px}.os-monitor-kpis .total-box strong{margin:0;font-size:clamp(17px,1.7vw,21px)}</style>';
echo '<div class="totals os-monitor-kpis" style="margin-bottom:12px"><div class="total-box"><span>Total em produtos</span><strong>'.os_money($sumP).'</strong></div><div class="total-box"><span>Total em serviços</span><strong>'.os_money($sumS).'</strong></div><div class="total-box"><span>Total geral</span><strong>'.os_money($sumG).'</strong></div></div>';
echo '<div class="card os-mon-grid-card"><div class="card-head">Ordens de Serviço</div><div class="card-body table-wrap os-monitor-table-wrap">'.nexa_grid_assets().'<table class="table os-monitor-table"'.nexa_grid_auto_attrs($pdo,'auto_os_monitor').'><thead><tr><th>O.S.</th><th>Abertura</th><th>Cliente</th><th>Status</th><th>Itens</th><th class="num">Produtos</th><th class="num">Serviços</th><th class="num">Total</th><th>Faturamento</th>';
foreach($osCf as $f)echo '<th data-ntg-col="cf_'.(int)$f['id'].'" data-ntg-hidden="1">'.os_e($f['label']).'</th>';
echo '<th>Ações</th></tr></thead><tbody>';
if(!$rows)echo '<tr><td colspan="'.(10+count($osCf)).'" class="muted">Nenhuma O.S. encontrada.</td></tr>';
foreach($rows as $r){
 $rowColor=os_ui_hex_color(isset($r['status_color'])?$r['status_color']:null,'#64748B');
 echo '<tr class="os-status-row" style="--os-row-status:'.os_e($rowColor).'"><td data-label="O.S." class="os-primary-cell"><b>#'.str_pad((string)$r['os_number'],6,'0',STR_PAD_LEFT).'</b></td><td data-label="Abertura">'.os_e(date('d/m/Y H:i',strtotime($r['opened_at']))).'</td><td data-label="Cliente"><b>'.os_e($r['person_name_snapshot']?:'Sem cliente').'</b><div class="small muted">'.os_e($r['person_document_snapshot']).'</div></td><td data-label="Status"><span class="badge" style="background:color-mix(in srgb,'.os_e($rowColor).' 14%,#fff);color:'.os_e($rowColor).';border:1px solid color-mix(in srgb,'.os_e($rowColor).' 35%,#d4dbe4)">'.os_e($r['status_name']?:'Sem status').'</span></td><td data-label="Itens">'.(int)$r['item_count'].'</td><td data-label="Produtos" class="num">'.os_money($r['total_products']).'</td><td data-label="Serviços" class="num">'.os_money($r['total_services']).'</td><td data-label="Total" class="num"><b>'.os_money($r['total_general']).'</b></td><td data-label="Faturamento">'.os_e($r['billing_status']).'</td>';
 foreach($osCf as $f)echo '<td data-label="'.os_e($f['label']).'">'.os_e($osCfVals[(int)$r['id']][(int)$f['id']]??'').'</td>';
 echo '<td data-label="Ações" class="os-actions-cell"><div class="os-row-actions"><a class="btn btn-outline btn-sm" href="os_editar.php?id='.(int)$r['id'].'">Abrir</a><a class="btn btn-secondary btn-sm" href="os_imprimir.php?id='.(int)$r['id'].'">Imprimir</a>';
 if($r['billing_status']==='PENDENTE' && (float)$r['total_general']>0) echo ' <a class="btn btn-success btn-sm" href="os_faturar.php?id='.(int)$r['id'].'">Faturar</a>';
 if($r['billing_status']==='FATURADA') echo ' <a class="btn btn-outline btn-sm" href="os_faturar.php?id='.(int)$r['id'].'">Fiscal</a>';
 if($r['billing_status']==='ENVIADA_PDV') echo ' <a class="btn btn-danger btn-sm" href="os_faturar.php?id='.(int)$r['id'].'">Regularizar</a>';
 echo '</div></td></tr>';
}
echo '</tbody></table></div></div>';
echo '</div>'; // .os-mon-page
?>
<script>
(function(){
  // Status/Faturamento com vários marcados: atualiza o texto da caixa, "Limpar" e fecha ao clicar fora.
  var boxes = document.querySelectorAll('.os-ms');
  boxes.forEach(function(box){
    var txt = box.querySelector('.os-ms-text'), plural = box.getAttribute('data-plural') || 'itens';
    function refresh(){
      var n = Array.prototype.filter.call(box.querySelectorAll('input[type=checkbox]'), function(i){ return i.checked; })
        .map(function(i){ return i.parentNode.textContent.trim(); });
      txt.textContent = !n.length ? 'Todos' : (n.length === 1 ? n[0] : n.length + ' ' + plural);
    }
    box.addEventListener('change', refresh);
    var clr = box.querySelector('.os-ms-clear');
    if (clr) clr.addEventListener('click', function(){ box.querySelectorAll('input[type=checkbox]').forEach(function(i){ i.checked = false; }); refresh(); });
  });
  document.addEventListener('click', function(e){ boxes.forEach(function(b){ if (b.open && !b.contains(e.target)) b.open = false; }); });
})();
</script>
<?php
os_page_end();
