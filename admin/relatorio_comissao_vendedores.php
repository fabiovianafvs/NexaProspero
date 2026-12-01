<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_gestao.php';
require_once __DIR__ . '/../config/commercial_rules.php';
require_once __DIR__ . '/../config/company_sequences.php';
require_once __DIR__ . '/../config/os_commission.php';

$cid=(int)COMPANY_ID;
commercial_ensure_schema($pdo);
$from=trim((string)($_GET['from'] ?? date('Y-m-01')));
$to=trim((string)($_GET['to'] ?? date('Y-m-d')));
$sellerId=(int)($_GET['seller_id'] ?? 0);
$origin=strtoupper(trim((string)($_GET['origem'] ?? '')));
if(!in_array($origin,['','VENDAS','OS'],true))$origin='';
$itemType=strtoupper(trim((string)($_GET['tipo'] ?? '')));
if(!in_array($itemType,['','PRODUTO','SERVICO'],true))$itemType='';
$mode=($_GET['modo'] ?? '')==='detalhado'?'detalhado':'resumido';
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$from))$from=date('Y-m-01');
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$to))$to=date('Y-m-d');

function rcv_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function rcv_money($v):string{return 'R$ '.number_format((float)$v,2,',','.');}
function rcv_pct($v):string{return $v===null?'—':number_format((float)$v,2,',','.').'%';}
function rcv_qty($v):string{$v=(float)$v;return abs($v-round($v))<0.00005?number_format($v,0,',','.'):rtrim(rtrim(number_format($v,4,',','.'),'0'),',');}
function rcv_date($v):string{$t=strtotime((string)$v);return $t?date('d/m/Y',$t):'';}
function rcv_num6($n):string{return str_pad((string)$n,6,'0',STR_PAD_LEFT);}

$hasOs=false;
try{$st=$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('os_orders','os_order_items')");$hasOs=(int)$st->fetchColumn()===2;}catch(Throwable $e){$hasOs=false;}

// Vendedores e técnicos (mesma lista do campo Vendedor/Técnico da O.S.: vendedor ou colaborador).
$people=[];
try{$st=$pdo->prepare("SELECT id,name FROM finance_people WHERE company_id=? AND active=1 AND (COALESCE(is_seller,0)=1 OR COALESCE(is_employee,0)=1) ORDER BY name,id");$st->execute([$cid]);$people=$st->fetchAll(PDO::FETCH_ASSOC)?:[];}catch(Throwable $e){$people=[];}

$errors=[];
$summary=[];// person_id => totais
$docs=[];// person_id => [chave => documento (O.S. ou venda)]
$ensure=static function(int $pid,string $name)use(&$summary,&$docs):void{
  if(!isset($summary[$pid])){$summary[$pid]=['name'=>$name,'orders'=>0,'os'=>0,'value'=>0.0,'base'=>0.0,'base_nopct'=>0.0,'commission'=>0.0];$docs[$pid]=[];}
  elseif($summary[$pid]['name']===''&&$name!=='')$summary[$pid]['name']=$name;
};

// 1) Vendas (PDV e pedidos): comissão gravada na própria venda, sobre a venda inteira. Pedidos gerados
//    pelo faturamento da O.S. ficam de fora aqui: a comissão deles sai por item, na O.S.
$salePedidoIds=[];
if($origin!=='OS'){
  $where=["p.company_id=?","DATE(COALESCE(p.created_at,NOW())) BETWEEN ? AND ?","LOWER(COALESCE(p.status,'')) = 'finalizado'","COALESCE(p.seller_id,0)>0","COALESCE(p.source,'') NOT IN ('ordem_servico','ordem_servico_lote')"];
  $params=[$cid,$from,$to];
  if($hasOs){$where[]="NOT EXISTS (SELECT 1 FROM os_orders o WHERE o.company_id=p.company_id AND o.pedido_id=p.id AND o.billing_status='FATURADA')";}
  if($sellerId>0){$where[]='p.seller_id=?';$params[]=$sellerId;}
  try{
    $st=$pdo->prepare("SELECT p.*, fp.name AS seller_name FROM pedidos p LEFT JOIN finance_people fp ON fp.company_id=p.company_id AND fp.id=p.seller_id WHERE ".implode(' AND ',$where)." ORDER BY p.created_at, p.id");
    $st->execute($params);
    foreach($st->fetchAll(PDO::FETCH_ASSOC)?:[] as $p){
      $pid=(int)$p['seller_id'];$ensure($pid,(string)($p['seller_name']??''));
      $total=(float)$p['total'];
      $pct=os_commission_pct_or_null($p['seller_commission_percent']??null);
      $base=(float)($p['seller_commission_base']??0);
      if($base<=0)$base=$total;// vendas antigas sem a base gravada: base = valor da venda
      $amount=$pct===null?0.0:(float)($p['seller_commission_amount']??0);
      $salePedidoIds[(int)$p['id']]=true;
      $docs[$pid]['P'.(int)$p['id']]=['kind'=>'PED','id'=>(int)$p['id'],'pedido_id'=>(int)$p['id'],'number'=>company_sequence_display($p,'pedidos'),'date'=>(string)$p['created_at'],'customer'=>trim((string)($p['nome_cliente']??'')),'doc_total'=>$total,'value'=>$total,'discount'=>0.0,'base'=>$base,'pct'=>$pct,'pct_label'=>rcv_pct($pct),'amount'=>$amount,'items'=>[]];
      $s=&$summary[$pid];$s['orders']++;$s['value']+=$total;$s['base']+=$base;if($pct===null)$s['base_nopct']+=$base;$s['commission']+=$amount;unset($s);
    }
  }catch(Throwable $e){$errors[]='Vendas: '.$e->getMessage();}
  // Itens das vendas (só no detalhado).
  if($mode==='detalhado' && $salePedidoIds){
    try{
      $byPed=[];
      foreach(array_chunk(array_keys($salePedidoIds),300) as $chunk){
        $ph=implode(',',array_fill(0,count($chunk),'?'));
        $st=$pdo->prepare("SELECT pi.pedido_id, pi.qtd, pi.preco_unit, pi.total, pr.nome FROM pedido_itens pi LEFT JOIN produtos pr ON pr.company_id=pi.company_id AND pr.id=pi.produto_id WHERE pi.company_id=? AND pi.pedido_id IN ($ph) ORDER BY pi.pedido_id, pi.id");
        $st->execute(array_merge([$cid],$chunk));
        foreach($st->fetchAll(PDO::FETCH_ASSOC)?:[] as $it)$byPed[(int)$it['pedido_id']][]=['description'=>(string)($it['nome']??'Item'),'quantity'=>(float)$it['qtd'],'unit_price'=>(float)$it['preco_unit'],'line_total'=>(float)$it['total']];
      }
      foreach($docs as $pid=>&$list)foreach($list as &$d)if($d['kind']==='PED')$d['items']=$byPed[$d['id']]??[];
      unset($list,$d);
    }catch(Throwable $e){$errors[]='Itens das vendas: '.$e->getMessage();}
  }
}

// 2) O.S. faturadas: comissão por item, para o Vendedor/Técnico de cada item.
$osWithout=0;$liveCount=0;
if($origin!=='VENDAS' && $hasOs){
  try{
    $res=os_commission_report_items($pdo,$cid,$from,$to,$sellerId,$itemType);
    $osWithout=(int)$res['without_responsible'];
    foreach($res['rows'] as $r){
      if(!$r['frozen'])$liveCount++;
      $pid=$r['person_id'];$ensure($pid,$r['person_name']);
      $key='O'.$r['order_id'];
      if(!isset($docs[$pid][$key])){
        $docs[$pid][$key]=['kind'=>'OS','id'=>$r['order_id'],'pedido_id'=>$r['pedido_id'],'number'=>$r['os_number'],'date'=>$r['billed_at'],'customer'=>$r['customer'],'doc_total'=>$r['os_total'],'value'=>0.0,'discount'=>0.0,'base'=>0.0,'pct'=>null,'pcts'=>[],'amount'=>0.0,'items'=>[]];
        $summary[$pid]['os']++;
      }
      $d=&$docs[$pid][$key];
      $d['value']+=$r['line_total'];$d['discount']+=$r['discount'];$d['base']+=$r['base'];$d['amount']+=$r['amount'];
      $d['pcts'][$r['percent']===null?'sem':number_format((float)$r['percent'],2,'.','')]=true;
      $d['items'][]=$r;unset($d);
      $s=&$summary[$pid];$s['value']+=$r['line_total'];$s['base']+=$r['base'];if($r['percent']===null)$s['base_nopct']+=$r['base'];$s['commission']+=$r['amount'];unset($s);
    }
  }catch(Throwable $e){$errors[]='O.S.: '.$e->getMessage();}
}

// Número do pedido gerado pelo faturamento da O.S. (pela numeração da empresa).
$pedidoNumbers=[];
$osPedIds=[];foreach($docs as $list)foreach($list as $d)if($d['kind']==='OS'&&$d['pedido_id']>0)$osPedIds[$d['pedido_id']]=true;
if($osPedIds){
  try{foreach(array_chunk(array_keys($osPedIds),300) as $chunk){$ph=implode(',',array_fill(0,count($chunk),'?'));$st=$pdo->prepare("SELECT * FROM pedidos WHERE company_id=? AND id IN ($ph)");$st->execute(array_merge([$cid],$chunk));foreach($st->fetchAll(PDO::FETCH_ASSOC)?:[] as $p)$pedidoNumbers[(int)$p['id']]=company_sequence_display($p,'pedidos');}}catch(Throwable $e){}
}
foreach($docs as $pid=>&$list){
  foreach($list as &$d){
    if($d['kind']!=='OS')continue;
    $p=array_keys($d['pcts']);
    $d['pct']=count($p)===1&&$p[0]!=='sem'?(float)$p[0]:null;
    $d['pct_label']=count($p)===1?($p[0]==='sem'?'sem':rcv_pct((float)$p[0])):'vários';
  }
  unset($d);
  uasort($list,static fn($a,$b)=>strcmp((string)$a['date'],(string)$b['date']) ?: ((int)$a['number']<=>(int)$b['number']));
}
unset($list);
foreach($summary as $pid=>&$s){if($s['name']==='')$s['name']='Vendedor #'.$pid;}unset($s);
uasort($summary,static fn($a,$b)=>($b['commission']<=>$a['commission']) ?: strcasecmp($a['name'],$b['name']));

$totals=['orders'=>0,'os'=>0,'value'=>0.0,'base'=>0.0,'base_nopct'=>0.0,'commission'=>0.0];
$osDistinct=[];
foreach($summary as $pid=>$s){$totals['orders']+=$s['orders'];$totals['value']+=$s['value'];$totals['base']+=$s['base'];$totals['base_nopct']+=$s['base_nopct'];$totals['commission']+=$s['commission'];foreach($docs[$pid] as $d)if($d['kind']==='OS')$osDistinct[$d['id']]=true;}
$totals['os']=count($osDistinct);
$cols=os_commission_columns($pdo);

$docLabel=static function(array $d)use($pedidoNumbers):string{
  if($d['kind']==='PED')return 'Venda · Pedido #'.rcv_h(rcv_num6($d['number']));
  $s='<a href="os_editar.php?id='.(int)$d['id'].'">O.S. #'.rcv_h(rcv_num6($d['number'])).'</a>';
  if($d['pedido_id']>0)$s.='<div class="rcv-muted" style="font-size:12px;font-weight:600">Pedido #'.rcv_h(rcv_num6($pedidoNumbers[$d['pedido_id']]??$d['pedido_id'])).'</div>';
  return $s;
};
$pctCell=static function($pct,string $label,string $source=''):string{
  if($label==='sem')return '<span class="rcv-tag none">sem %</span>';
  if($pct===null)return rcv_h($label);
  if($source==='PRODUTO')return '<span class="rcv-tag prod" title="% do produto/serviço">'.rcv_h(rcv_pct($pct)).'</span>';
  if($source==='VENDEDOR')return '<span class="rcv-tag vend" title="% do vendedor/técnico">'.rcv_h(rcv_pct($pct)).'</span>';
  return rcv_h(rcv_pct($pct));
};
$qs=static function(array $over)use($from,$to,$sellerId,$origin,$itemType,$mode):string{return http_build_query(array_merge(['from'=>$from,'to'=>$to,'seller_id'=>$sellerId?:'','origem'=>$origin,'tipo'=>$itemType,'modo'=>$mode],$over));};
$companyName='';try{$st=$pdo->prepare('SELECT name FROM companies WHERE id=? LIMIT 1');$st->execute([$cid]);$companyName=(string)($st->fetchColumn()?:'');}catch(Throwable $e){}
$sellerLabel='';if($sellerId>0){foreach($people as $pp)if((int)$pp['id']===$sellerId)$sellerLabel=(string)$pp['name'];}

$GLOBALS['ADMIN_LAYOUT_WIDE']=true;
admin_topbar('Comissão de vendedores','relatorio_comissao_vendedores');
$filtersLabel='Período '.rcv_date($from).' a '.rcv_date($to).($sellerLabel!==''?' · '.$sellerLabel:'').($origin==='VENDAS'?' · só vendas':($origin==='OS'?' · só O.S.':'')).($itemType==='SERVICO'?' · só serviços da O.S.':($itemType==='PRODUTO'?' · só produtos da O.S.':''));
?>
<style>
.rcv-filter{display:grid;grid-template-columns:155px 155px minmax(190px,1fr) 165px 160px 130px auto;gap:10px;align-items:end}.rcv-filter label{margin:0!important;display:flex;flex-direction:column;gap:5px}.rcv-filter input,.rcv-filter select{height:42px!important;min-height:0!important;margin:0!important;padding-top:0!important;padding-bottom:0!important;box-sizing:border-box}.rcv-actions{display:flex;gap:8px;align-items:flex-end}.rcv-actions .btn{display:inline-flex!important;align-items:center;justify-content:center;height:42px!important;min-height:0!important;margin:0!important;padding:0 16px!important;box-sizing:border-box;white-space:nowrap;width:auto!important}.rcv-cards{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:8px;margin:10px 0}.rcv-card{border:1px solid #dbe4f0;background:#fff;border-radius:12px;padding:7px 12px}.rcv-card span{display:block;color:#64748b;font-size:11px;font-weight:850;text-transform:uppercase;letter-spacing:.02em}.rcv-card strong{display:block;color:#0b1f5b;font-size:17px;margin-top:1px;line-height:1.25}.rcv-head h1{font-size:22px}.rcv-head .rcv-intro{font-size:13px;line-height:1.4}.rcv-box{padding:12px 14px!important}
.rcv-table{width:100%;border-collapse:collapse;min-width:980px}.rcv-table th,.rcv-table td{padding:7px 9px;border-bottom:1px solid #e5edf6;vertical-align:top}.rcv-table th{background:#f8fbff;text-align:left;font-size:12px;white-space:nowrap}.rcv-num,.rcv-table .rcv-num{text-align:right;white-space:nowrap}.rcv-muted{color:#64748b}
.rcv-group td{background:#e8f0ff;font-weight:900;color:#0b1f5b;border-top:2px solid #c7d7f3;font-size:15px}.rcv-detail .rcv-doc td{background:#f8fbff;font-weight:800;border-top:1px solid #cfdcef}.rcv-item td{font-size:13px;color:#334155}.rcv-sub td{background:#f1f5fb;font-weight:900}
.rcv-tag{display:inline-block;font-size:11px;font-weight:850;border-radius:999px;padding:1px 8px;background:#eef2f7;color:#475569;white-space:nowrap}.rcv-tag.prod{background:#ecfdf5;color:#047857}.rcv-tag.vend{background:#eff6ff;color:#1d4ed8}.rcv-tag.none{background:#fff7ed;color:#c2410c}
.rcv-note{margin-top:10px;font-size:13px;color:#475569;line-height:1.45}.rcv-h2{margin:0 0 8px;color:var(--admin-primary);font-size:16px}.rcv-modes{display:inline-flex;border:1px solid #cbd5e1;border-radius:10px;overflow:hidden}.rcv-modes a{padding:7px 14px;font-weight:800;text-decoration:none;color:#334155;background:#fff}.rcv-modes a.on{background:var(--admin-primary,#1d4ed8);color:#fff}
@media(max-width:1200px){.rcv-filter{grid-template-columns:1fr 1fr 1fr}.rcv-cards{grid-template-columns:1fr 1fr}}
@media(max-width:700px){.rcv-filter,.rcv-cards{grid-template-columns:1fr}}
@media screen{.rcv-print-head,.rcv-print-totals,.rcv-print-foot{display:none}}
@media print{
html{zoom:1!important}html,body{height:auto!important;min-height:0!important;overflow:visible!important;background:#fff!important}
body>*:not(.container),.container>*:not(.rcv-report),.rcv-noprint,.rcv-head,.rcv-cards{display:none!important}
.container{margin:0!important;padding:0!important;max-width:none!important;width:auto!important}
.rcv-report{font-family:Arial,Helvetica,sans-serif;color:#111;font-size:8pt}
.rcv-report .mg-card{border:0!important;box-shadow:none!important;padding:0!important;margin:0 0 6px!important;border-radius:0!important;background:#fff!important}
.rcv-report .table-wrap{overflow:visible!important}
.rcv-print-head{display:grid;grid-template-columns:1fr auto 1fr;gap:8px;align-items:end;border-bottom:1.5px solid #111;padding:0 0 3px;margin-bottom:4px}
.rcv-print-head b{font-size:11pt}.rcv-print-head .c{text-align:center;font-size:10pt;font-weight:900}.rcv-print-head .r{text-align:right;font-size:7.5pt}.rcv-print-head .l{font-size:7.5pt}
.rcv-print-totals{display:flex;flex-wrap:wrap;gap:3px 14px;border:1px solid #999;padding:3px 6px;margin:0 0 6px;font-size:8pt}.rcv-print-totals b{font-weight:900}
.rcv-h2{font-size:9pt!important;margin:6px 0 2px!important;color:#111!important}
.rcv-table{min-width:0!important;width:100%;font-size:7.5pt;border-collapse:collapse}
.rcv-table th,.rcv-table td{padding:1.5px 4px!important;border-bottom:.5px solid #bbb!important;line-height:1.2;font-size:7.5pt!important}
.rcv-table th{background:#e5e7eb!important;color:#111;border-bottom:1px solid #666!important}
.rcv-table thead{display:table-header-group}.rcv-table tr{break-inside:avoid;page-break-inside:avoid}
.rcv-group td{background:#d9dee7!important;color:#111!important;font-size:8pt!important;border-top:1px solid #666!important}
.rcv-detail .rcv-doc td{background:#f3f4f6!important;border-top:.5px solid #999!important}
.rcv-sub td{background:#eef0f3!important}
.rcv-item td{color:#222!important}
.rcv-table div[style]{font-size:6.5pt!important}
.rcv-tag{padding:0 3px;font-size:6.5pt;border:.5px solid #999;background:#fff!important;color:#111!important}
.rcv-note{font-size:6.5pt;margin-top:4px;color:#333}
.rcv-print-foot{display:block;text-align:right;font-size:6.5pt;font-style:italic;color:#444;border-top:.5px solid #999;margin-top:6px;padding-top:2px;break-inside:avoid}
a{color:inherit!important;text-decoration:none!important}
*{-webkit-print-color-adjust:exact;print-color-adjust:exact}
@page{size:A4 landscape;margin:7mm}
}
</style>
<div class="rcv-report">
<div class="rcv-print-head"><div class="l"><b><?=rcv_h($companyName)?></b></div><div class="c">Comissão de vendedores — <?=$mode==='detalhado'?'detalhado':'resumido'?></div><div class="r"><?=rcv_h($filtersLabel)?><br>Emitido em <?=rcv_h(date('d/m/Y H:i'))?></div></div>
<div class="rcv-print-totals"><span>Vendas: <b><?=(int)$totals['orders']?></b></span><span>O.S. faturadas: <b><?=(int)$totals['os']?></b></span><span>Valor lançado: <b><?=rcv_money($totals['value'])?></b></span><span>Base de cálculo: <b><?=rcv_money($totals['base'])?></b></span><span>Base sem %: <b><?=rcv_money($totals['base_nopct'])?></b></span><span>Comissão: <b><?=rcv_money($totals['commission'])?></b></span></div>
<div class="mg-card rcv-head rcv-box">
  <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap"><div><h1 style="margin:0;color:var(--admin-primary)">Comissão de vendedores — <?=$mode==='detalhado'?'detalhado':'resumido'?></h1><p class="rcv-muted rcv-intro" style="margin:4px 0 0">Vendas: comissão gravada na própria venda. O.S.: comissão de cada item para o <b>Vendedor/Técnico do item</b>, com o % do produto/serviço (ou, em branco, o % do vendedor), na data do faturamento. Sem percentual, aparece a base de cálculo (valores lançados) com comissão zero.</p><p class="rcv-muted" style="margin:3px 0 0;font-size:13px">Período de <?=rcv_h(rcv_date($from))?> a <?=rcv_h(rcv_date($to))?><?=$sellerLabel!==''?' · '.rcv_h($sellerLabel):''?><?=$origin==='VENDAS'?' · só vendas':($origin==='OS'?' · só O.S.':'')?><?=$itemType==='SERVICO'?' · só serviços da O.S.':($itemType==='PRODUTO'?' · só produtos da O.S.':'')?></p></div>
  <div class="rcv-noprint" style="display:flex;gap:8px;align-items:center"><div class="rcv-modes"><a href="?<?=rcv_h($qs(['modo'=>'resumido']))?>" class="<?=$mode==='resumido'?'on':''?>">Resumido</a><a href="?<?=rcv_h($qs(['modo'=>'detalhado']))?>" class="<?=$mode==='detalhado'?'on':''?>">Detalhado</a></div><button type="button" class="btn" onclick="window.print()">🖨 Imprimir</button></div></div>
  <?php foreach($errors as $err): ?><div class="msg" style="margin-top:12px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca"><?=rcv_h($err)?></div><?php endforeach; ?>
  <form method="get" class="rcv-filter" style="margin-top:10px">
    <label>De<input type="date" name="from" value="<?=rcv_h($from)?>"></label>
    <label>Até<input type="date" name="to" value="<?=rcv_h($to)?>"></label>
    <label>Vendedor/Técnico<select name="seller_id"><option value="">Todos</option><?php foreach($people as $s): ?><option value="<?=(int)$s['id']?>" <?= $sellerId===(int)$s['id']?'selected':'' ?>><?=rcv_h($s['name'])?></option><?php endforeach; ?></select></label>
    <label>Origem<select name="origem"><option value="">Vendas e O.S.</option><option value="VENDAS" <?=$origin==='VENDAS'?'selected':''?>>Só vendas (PDV/pedidos)</option><option value="OS" <?=$origin==='OS'?'selected':''?>>Só O.S.</option></select></label>
    <label>Itens da O.S.<select name="tipo"><option value="">Produtos e serviços</option><option value="SERVICO" <?=$itemType==='SERVICO'?'selected':''?>>Só serviços</option><option value="PRODUTO" <?=$itemType==='PRODUTO'?'selected':''?>>Só produtos</option></select></label>
    <label>Relatório<select name="modo"><option value="resumido" <?=$mode==='resumido'?'selected':''?>>Resumido</option><option value="detalhado" <?=$mode==='detalhado'?'selected':''?>>Detalhado</option></select></label>
    <div class="rcv-actions"><button class="btn btn-primary">Filtrar</button><a class="btn" href="relatorio_comissao_vendedores.php">Limpar</a></div>
  </form>
</div>
<div class="rcv-cards">
  <div class="rcv-card"><span>Vendas</span><strong><?=number_format((int)$totals['orders'],0,',','.')?></strong></div>
  <div class="rcv-card"><span>O.S. faturadas</span><strong><?=number_format((int)$totals['os'],0,',','.')?></strong></div>
  <div class="rcv-card"><span>Base de cálculo</span><strong><?=rcv_money($totals['base'])?></strong></div>
  <div class="rcv-card"><span>Base sem percentual</span><strong><?=rcv_money($totals['base_nopct'])?></strong></div>
  <div class="rcv-card"><span>Comissão</span><strong><?=rcv_money($totals['commission'])?></strong></div>
</div>

<div class="mg-card rcv-box"><h2 class="rcv-h2">Resumo por vendedor/técnico</h2><div class="table-wrap"><table class="rcv-table"><thead><tr><th>Vendedor/Técnico</th><th class="rcv-num">Vendas</th><th class="rcv-num">O.S.</th><th class="rcv-num">Valor lançado</th><th class="rcv-num">Base de cálculo</th><th class="rcv-num">Base sem %</th><th class="rcv-num">Comissão</th></tr></thead><tbody>
<?php if(!$summary): ?><tr><td colspan="7" class="rcv-muted">Nenhuma venda ou O.S. faturada com vendedor/técnico no período.</td></tr><?php endif; ?>
<?php foreach($summary as $r): ?>
<tr><td><strong><?=rcv_h($r['name'])?></strong></td><td class="rcv-num"><?=(int)$r['orders']?></td><td class="rcv-num"><?=(int)$r['os']?></td><td class="rcv-num"><?=rcv_money($r['value'])?></td><td class="rcv-num"><?=rcv_money($r['base'])?></td><td class="rcv-num"><?=$r['base_nopct']>0.004?rcv_money($r['base_nopct']):'—'?></td><td class="rcv-num"><strong><?=rcv_money($r['commission'])?></strong></td></tr>
<?php endforeach; ?>
<?php if(count($summary)>1): ?><tr class="rcv-sub"><td>Total</td><td class="rcv-num"><?=(int)$totals['orders']?></td><td class="rcv-num"><?=(int)$totals['os']?></td><td class="rcv-num"><?=rcv_money($totals['value'])?></td><td class="rcv-num"><?=rcv_money($totals['base'])?></td><td class="rcv-num"><?=$totals['base_nopct']>0.004?rcv_money($totals['base_nopct']):'—'?></td><td class="rcv-num"><?=rcv_money($totals['commission'])?></td></tr><?php endif; ?>
</tbody></table></div></div>

<?php if($summary): $det=$mode==='detalhado'; $span=$det?11:9; ?>
<div class="mg-card rcv-box <?=$mode==='detalhado'?'rcv-detail':''?>" style="margin-top:10px"><h2 class="rcv-h2"><?=$mode==='detalhado'?'O.S. faturadas e vendas, com os itens':'O.S. faturadas e vendas'?></h2><div class="table-wrap"><table class="rcv-table"><thead><tr><th>Documento</th><th>Data</th><th>Cliente</th><th><?=$det?'Item':'Itens'?></th><?php if($det): ?><th class="rcv-num">Qtd.</th><th class="rcv-num">Unitário</th><?php endif; ?><th class="rcv-num">Valor</th><th class="rcv-num">Desconto</th><th class="rcv-num">Base</th><th class="rcv-num">%</th><th class="rcv-num">Comissão</th></tr></thead><tbody>
<?php foreach($summary as $pid=>$s): if(empty($docs[$pid]))continue; ?>
<tr class="rcv-group"><td colspan="<?=$span?>"><?=rcv_h($s['name'])?> — <?=(int)$s['os']?> O.S. · <?=(int)$s['orders']?> venda(s)</td></tr>
<?php foreach($docs[$pid] as $d): $isOs=$d['kind']==='OS'; $nItems=count($d['items']); ?>
<tr class="rcv-doc"><td><?=$docLabel($d)?></td><td><?=rcv_h(rcv_date($d['date']))?></td><td><?=rcv_h($d['customer']?:'—')?><?php if($isOs && abs($d['doc_total']-$d['value'])>0.009): ?><div class="rcv-muted" style="font-size:12px;font-weight:600">Total da O.S.: <?=rcv_money($d['doc_total'])?></div><?php endif; ?></td><td class="rcv-muted"><?=$isOs?$nItems.' item(ns) do vendedor/técnico':'Comissão sobre a venda inteira'?></td><?php if($det): ?><td></td><td></td><?php endif; ?><td class="rcv-num"><?=rcv_money($d['value'])?></td><td class="rcv-num"><?=$d['discount']>0.004?rcv_money($d['discount']):'—'?></td><td class="rcv-num"><?=rcv_money($d['base'])?></td><td class="rcv-num"><?=$pctCell($d['pct'],$isOs?$d['pct_label']:($d['pct']===null?'sem':rcv_pct($d['pct'])))?></td><td class="rcv-num"><?=rcv_money($d['amount'])?></td></tr>
<?php if($mode==='detalhado'): foreach($d['items'] as $it): ?>
<tr class="rcv-item"><td></td><td></td><td class="rcv-muted"><?=$isOs?($it['item_type']==='PRODUTO'?'Produto':'Serviço'):''?></td><td><?=rcv_h($it['description'])?></td><td class="rcv-num"><?=rcv_h(rcv_qty($it['quantity']))?></td><td class="rcv-num"><?=rcv_money($it['unit_price'])?></td><td class="rcv-num"><?=rcv_money($it['line_total'])?></td>
<?php if($isOs): ?><td class="rcv-num"><?=$it['discount']>0.004?rcv_money($it['discount']):'—'?></td><td class="rcv-num"><?=rcv_money($it['base'])?></td><td class="rcv-num"><?=$pctCell($it['percent'],$it['percent']===null?'sem':rcv_pct($it['percent']),$it['source'])?></td><td class="rcv-num"><?=rcv_money($it['amount'])?></td><?php else: ?><td></td><td></td><td></td><td></td><?php endif; ?></tr>
<?php endforeach; endif; ?>
<?php endforeach; ?>
<tr class="rcv-sub"><td colspan="<?=$span-5?>">Total de <?=rcv_h($s['name'])?></td><td class="rcv-num"><?=rcv_money($s['value'])?></td><td></td><td class="rcv-num"><?=rcv_money($s['base'])?></td><td></td><td class="rcv-num"><?=rcv_money($s['commission'])?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<div class="rcv-note">
  O.S.: base = valor do item menos a parte proporcional do desconto geral da O.S. (acréscimos não entram). O % vem do campo <b>Comissão (%)</b> do produto/serviço (<span class="rcv-tag prod">verde</span>); em branco, vale o <b>Comissão do vendedor (%)</b> do cadastro da pessoa (<span class="rcv-tag vend">azul</span>). <span class="rcv-tag none">sem %</span> = nenhum dos dois informado: aparece a base de cálculo e a comissão fica zero. Na O.S. com vários técnicos, cada um vê só os itens dele (o total da O.S. aparece abaixo do cliente).
  <?php if($osWithout>0): ?><br><b><?=(int)$osWithout?> item(ns)</b> de O.S. faturadas no período estão sem Vendedor/Técnico e não entram no relatório.<?php endif; ?>
  <?php if(!$cols['items']): ?><br>Para gravar a comissão no faturamento (e o campo Comissão (%) aparecer no produto), aplique a atualização "Comissão por produto/serviço e por item da O.S. v1" no Atualizador do Banco.<?php elseif($liveCount>0): ?><br><?=(int)$liveCount?> item(ns) foram faturados antes desta atualização: a comissão deles é calculada com os percentuais atuais.<?php endif; ?>
</div></div>
<?php endif; ?>
<div class="rcv-print-foot">Emitido por Software Nexa Próspero</div>
</div>
<?php admin_footer(); ?>
