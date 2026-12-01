<?php
declare(strict_types=1);
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
require __DIR__ . '/_gestao.php';
require_once __DIR__ . '/../config/commercial_rules.php';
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
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$from))$from=date('Y-m-01');
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$to))$to=date('Y-m-d');

function rcv_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function rcv_money($v):string{return 'R$ '.number_format((float)$v,2,',','.');}
function rcv_pct($v):string{return $v===null?'—':number_format((float)$v,2,',','.').'%';}
function rcv_qty($v):string{$v=(float)$v;return abs($v-round($v))<0.00005?number_format($v,0,',','.'):rtrim(rtrim(number_format($v,4,',','.'),'0'),',');}

$hasOs=false;
try{$st=$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('os_orders','os_order_items')");$hasOs=(int)$st->fetchColumn()===2;}catch(Throwable $e){$hasOs=false;}

// Vendedores e técnicos (mesma lista do campo Vendedor/Técnico da O.S.: vendedor ou colaborador).
$people=[];
try{$st=$pdo->prepare("SELECT id,name FROM finance_people WHERE company_id=? AND active=1 AND (COALESCE(is_seller,0)=1 OR COALESCE(is_employee,0)=1) ORDER BY name,id");$st->execute([$cid]);$people=$st->fetchAll(PDO::FETCH_ASSOC)?:[];}catch(Throwable $e){$people=[];}

$summary=[];// person_id => linha do resumo
$sumRow=static function(array &$summary,int $pid,string $name):void{
  if(!isset($summary[$pid]))$summary[$pid]=['name'=>$name,'orders'=>0,'sales'=>0.0,'sales_base'=>0.0,'sales_commission'=>0.0,'min_pct'=>null,'max_pct'=>null,'os'=>[],'os_items'=>0,'os_base'=>0.0,'os_commission'=>0.0];
  elseif($summary[$pid]['name']==='' && $name!=='')$summary[$pid]['name']=$name;
};
$errors=[];

// 1) Vendas (PDV e pedidos): comissão gravada na própria venda. Pedidos gerados pelo faturamento
//    da O.S. ficam de fora aqui: a comissão deles sai por item, na parte das O.S.
if($origin!=='OS'){
  $where=["p.company_id=?","DATE(COALESCE(p.created_at,NOW())) BETWEEN ? AND ?","LOWER(COALESCE(p.status,'')) = 'finalizado'","COALESCE(p.seller_id,0)>0","COALESCE(p.source,'') NOT IN ('ordem_servico','ordem_servico_lote')"];
  $params=[$cid,$from,$to];
  if($hasOs){$where[]="NOT EXISTS (SELECT 1 FROM os_orders o WHERE o.company_id=p.company_id AND o.pedido_id=p.id AND o.billing_status='FATURADA')";}
  if($sellerId>0){$where[]='p.seller_id=?';$params[]=$sellerId;}
  try{
    $sql="SELECT p.seller_id, fp.name seller_name, COUNT(*) orders_count, COALESCE(SUM(p.total),0) sales_total, COALESCE(SUM(p.seller_commission_base),0) commission_base, COALESCE(SUM(p.seller_commission_amount),0) commission_amount, MIN(p.seller_commission_percent) min_pct, MAX(p.seller_commission_percent) max_pct FROM pedidos p LEFT JOIN finance_people fp ON fp.company_id=p.company_id AND fp.id=p.seller_id WHERE ".implode(' AND ',$where)." GROUP BY p.seller_id,fp.name";
    $st=$pdo->prepare($sql);$st->execute($params);
    foreach($st->fetchAll(PDO::FETCH_ASSOC)?:[] as $r){
      $pid=(int)$r['seller_id'];$sumRow($summary,$pid,(string)($r['seller_name']??''));
      $s=&$summary[$pid];
      $s['orders']+=(int)$r['orders_count'];$s['sales']+=(float)$r['sales_total'];$s['sales_base']+=(float)$r['commission_base'];$s['sales_commission']+=(float)$r['commission_amount'];
      $s['min_pct']=$r['min_pct'];$s['max_pct']=$r['max_pct'];
      unset($s);
    }
  }catch(Throwable $e){$errors[]='Vendas: '.$e->getMessage();}
}

// 2) O.S. faturadas: comissão por item, para o Vendedor/Técnico de cada item.
$osRows=[];$osWithout=0;
if($origin!=='VENDAS' && $hasOs){
  try{
    $res=os_commission_report_items($pdo,$cid,$from,$to,$sellerId,$itemType);
    $osRows=$res['rows'];$osWithout=(int)$res['without_responsible'];
    foreach($osRows as $r){
      $pid=$r['person_id'];$sumRow($summary,$pid,$r['person_name']);
      $summary[$pid]['os'][$r['order_id']]=true;$summary[$pid]['os_items']++;
      $summary[$pid]['os_base']+=$r['base'];$summary[$pid]['os_commission']+=$r['amount'];
    }
  }catch(Throwable $e){$errors[]='O.S.: '.$e->getMessage();}
}
foreach($summary as $pid=>&$s){if($s['name']==='')$s['name']='Vendedor #'.$pid;}unset($s);
uasort($summary,static function($a,$b){$ca=$a['sales_commission']+$a['os_commission'];$cb=$b['sales_commission']+$b['os_commission'];return $cb<=>$ca ?: strcasecmp($a['name'],$b['name']);});

$totals=['orders'=>0,'sales'=>0.0,'os'=>0,'base'=>0.0,'commission'=>0.0];
$allOs=[];
foreach($summary as $s){$totals['orders']+=$s['orders'];$totals['sales']+=$s['sales'];$totals['base']+=$s['sales_base']+$s['os_base'];$totals['commission']+=$s['sales_commission']+$s['os_commission'];foreach(array_keys($s['os']) as $o)$allOs[$o]=true;}
$totals['os']=count($allOs);

// Detalhe das O.S. agrupado por pessoa (na ordem do resumo).
$osByPerson=[];foreach($osRows as $r)$osByPerson[$r['person_id']][]=$r;
$cols=os_commission_columns($pdo);
$liveCount=0;foreach($osRows as $r)if(!$r['frozen'])$liveCount++;

$GLOBALS['ADMIN_LAYOUT_WIDE']=true;
admin_topbar('Comissão de vendedores','relatorio_comissao_vendedores');
?>
<style>
.rcv-filter{display:grid;grid-template-columns:150px 150px minmax(200px,1fr) 170px 150px auto;gap:10px;align-items:end}.rcv-cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:14px 0}.rcv-card{border:1px solid #dbe4f0;background:#fff;border-radius:18px;padding:14px}.rcv-card span{display:block;color:#64748b;font-size:12px;font-weight:850}.rcv-card strong{display:block;color:#0b1f5b;font-size:22px;margin-top:4px}
.rcv-table{width:100%;border-collapse:collapse;min-width:900px}.rcv-table th,.rcv-table td{padding:8px 10px;border-bottom:1px solid #e5edf6;vertical-align:top}.rcv-table th{background:#f8fbff;text-align:left;font-size:12px;white-space:nowrap}.rcv-num,.rcv-table .rcv-num{text-align:right;white-space:nowrap}.rcv-muted{color:#64748b}
.rcv-group td{background:#eef4ff;font-weight:900;color:#0b1f5b;border-top:2px solid #c7d7f3}.rcv-sub td{background:#f8fbff;font-weight:850}.rcv-tag{display:inline-block;font-size:11px;font-weight:850;border-radius:999px;padding:1px 8px;background:#eef2f7;color:#475569;white-space:nowrap}.rcv-tag.prod{background:#ecfdf5;color:#047857}.rcv-tag.vend{background:#eff6ff;color:#1d4ed8}.rcv-tag.none{background:#fef2f2;color:#b91c1c}
.rcv-note{margin-top:10px;font-size:13px;color:#475569;line-height:1.45}.rcv-h2{margin:0 0 10px;color:var(--admin-primary);font-size:18px}
@media(max-width:1100px){.rcv-filter{grid-template-columns:1fr 1fr}.rcv-cards{grid-template-columns:1fr 1fr}}
@media(max-width:700px){.rcv-filter,.rcv-cards{grid-template-columns:1fr}}
@media print{.admin-topbar,.admin-side-menu,.rcv-filter,.rcv-noprint,header,nav{display:none!important}.mg-card,.rcv-card{box-shadow:none!important;border-color:#cbd5e1!important}.rcv-table{min-width:0;font-size:11px}.rcv-table th,.rcv-table td{padding:4px 6px}body{background:#fff!important}}
</style>
<div class="mg-card">
  <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap"><div><h1 style="margin:0;color:var(--admin-primary)">Comissão de vendedores</h1><p class="rcv-muted" style="margin:5px 0 0">Vendas: comissão gravada na própria venda. O.S.: comissão de cada item para o <b>Vendedor/Técnico do item</b>, com o % do produto/serviço (ou, em branco, o % do vendedor), na data do faturamento.</p><p class="rcv-muted" style="margin:3px 0 0;font-size:13px">Período de <?=rcv_h(date('d/m/Y',strtotime($from)))?> a <?=rcv_h(date('d/m/Y',strtotime($to)))?></p></div><button type="button" class="btn rcv-noprint" onclick="window.print()">🖨 Imprimir</button></div>
  <?php foreach($errors as $err): ?><div class="msg" style="margin-top:12px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca"><?=rcv_h($err)?></div><?php endforeach; ?>
  <form method="get" class="rcv-filter" style="margin-top:14px">
    <label>De<input type="date" name="from" value="<?=rcv_h($from)?>"></label>
    <label>Até<input type="date" name="to" value="<?=rcv_h($to)?>"></label>
    <label>Vendedor/Técnico<select name="seller_id"><option value="">Todos</option><?php foreach($people as $s): ?><option value="<?=(int)$s['id']?>" <?= $sellerId===(int)$s['id']?'selected':'' ?>><?=rcv_h($s['name'])?></option><?php endforeach; ?></select></label>
    <label>Origem<select name="origem"><option value="">Vendas e O.S.</option><option value="VENDAS" <?=$origin==='VENDAS'?'selected':''?>>Só vendas (PDV/pedidos)</option><option value="OS" <?=$origin==='OS'?'selected':''?>>Só O.S.</option></select></label>
    <label>Itens da O.S.<select name="tipo"><option value="">Produtos e serviços</option><option value="SERVICO" <?=$itemType==='SERVICO'?'selected':''?>>Só serviços</option><option value="PRODUTO" <?=$itemType==='PRODUTO'?'selected':''?>>Só produtos</option></select></label>
    <div style="display:flex;gap:8px"><button class="btn btn-primary">Filtrar</button><a class="btn" href="relatorio_comissao_vendedores.php">Limpar</a></div>
  </form>
</div>
<div class="rcv-cards">
  <div class="rcv-card"><span>Vendas</span><strong><?=number_format((int)$totals['orders'],0,',','.')?></strong></div>
  <div class="rcv-card"><span>O.S. faturadas</span><strong><?=number_format((int)$totals['os'],0,',','.')?></strong></div>
  <div class="rcv-card"><span>Base de comissão</span><strong><?=rcv_money($totals['base'])?></strong></div>
  <div class="rcv-card"><span>Comissão</span><strong><?=rcv_money($totals['commission'])?></strong></div>
</div>

<div class="mg-card"><h2 class="rcv-h2">Resumo por vendedor/técnico</h2><div class="table-wrap"><table class="rcv-table"><thead><tr><th>Vendedor/Técnico</th><th class="rcv-num">Vendas</th><th class="rcv-num">Total vendido</th><th class="rcv-num">% vendas</th><th class="rcv-num">Comissão vendas</th><th class="rcv-num">O.S.</th><th class="rcv-num">Itens O.S.</th><th class="rcv-num">Base O.S.</th><th class="rcv-num">Comissão O.S.</th><th class="rcv-num">Comissão total</th></tr></thead><tbody>
<?php if(!$summary): ?><tr><td colspan="10" class="rcv-muted">Nenhuma venda ou O.S. faturada com vendedor/técnico no período.</td></tr><?php endif; ?>
<?php foreach($summary as $pid=>$r): $min=$r['min_pct'];$max=$r['max_pct'];$pctLabel=($min===null&&$max===null)?'—':(abs((float)$min-(float)$max)<0.0001?rcv_pct($min):rcv_pct($min).' a '.rcv_pct($max)); ?>
<tr><td><strong><?=rcv_h($r['name'])?></strong></td><td class="rcv-num"><?=(int)$r['orders']?></td><td class="rcv-num"><?=rcv_money($r['sales'])?></td><td class="rcv-num"><?=rcv_h($pctLabel)?></td><td class="rcv-num"><?=rcv_money($r['sales_commission'])?></td><td class="rcv-num"><?=count($r['os'])?></td><td class="rcv-num"><?=(int)$r['os_items']?></td><td class="rcv-num"><?=rcv_money($r['os_base'])?></td><td class="rcv-num"><?=rcv_money($r['os_commission'])?></td><td class="rcv-num"><strong><?=rcv_money($r['sales_commission']+$r['os_commission'])?></strong></td></tr>
<?php endforeach; ?>
<?php if(count($summary)>1): ?><tr class="rcv-sub"><td>Total</td><td class="rcv-num"><?=(int)$totals['orders']?></td><td class="rcv-num"><?=rcv_money($totals['sales'])?></td><td></td><td class="rcv-num"><?=rcv_money(array_sum(array_column($summary,'sales_commission')))?></td><td class="rcv-num"><?=(int)$totals['os']?></td><td class="rcv-num"><?=count($osRows)?></td><td class="rcv-num"><?=rcv_money(array_sum(array_column($summary,'os_base')))?></td><td class="rcv-num"><?=rcv_money(array_sum(array_column($summary,'os_commission')))?></td><td class="rcv-num"><?=rcv_money($totals['commission'])?></td></tr><?php endif; ?>
</tbody></table></div></div>

<?php if($origin!=='VENDAS' && $hasOs): ?>
<div class="mg-card" style="margin-top:14px"><h2 class="rcv-h2">Ordens de Serviço — comissão por item</h2><div class="table-wrap"><table class="rcv-table"><thead><tr><th>O.S.</th><th>Faturada em</th><th>Cliente</th><th>Item</th><th>Tipo</th><th class="rcv-num">Qtd.</th><th class="rcv-num">Valor</th><th class="rcv-num">Desconto</th><th class="rcv-num">Base</th><th class="rcv-num">%</th><th>% de onde</th><th class="rcv-num">Comissão</th></tr></thead><tbody>
<?php if(!$osRows): ?><tr><td colspan="12" class="rcv-muted">Nenhum item de O.S. faturada com Vendedor/Técnico no período.</td></tr><?php endif; ?>
<?php foreach($summary as $pid=>$s): if(empty($osByPerson[$pid]))continue; $list=$osByPerson[$pid]; $g=['line'=>0.0,'disc'=>0.0,'base'=>0.0,'amount'=>0.0]; ?>
<tr class="rcv-group"><td colspan="12"><?=rcv_h($s['name'])?> — <?=count($list)?> item(ns) em <?=count($s['os'])?> O.S.</td></tr>
<?php foreach($list as $r): $g['line']+=$r['line_total'];$g['disc']+=$r['discount'];$g['base']+=$r['base'];$g['amount']+=$r['amount'];
  $src=$r['percent']===null?'<span class="rcv-tag none">sem %</span>':($r['source']==='PRODUTO'?'<span class="rcv-tag prod">produto/serviço</span>':'<span class="rcv-tag vend">vendedor</span>'); ?>
<tr><td><a href="os_editar.php?id=<?=(int)$r['order_id']?>">#<?=rcv_h(str_pad((string)$r['os_number'],6,'0',STR_PAD_LEFT))?></a></td><td><?=rcv_h($r['billed_at']!==''?date('d/m/Y',strtotime($r['billed_at'])):'')?></td><td><?=rcv_h($r['customer']?:'—')?></td><td><?=rcv_h($r['description'])?></td><td><?=$r['item_type']==='PRODUTO'?'Produto':'Serviço'?></td><td class="rcv-num"><?=rcv_h(rcv_qty($r['quantity']))?></td><td class="rcv-num"><?=rcv_money($r['line_total'])?></td><td class="rcv-num"><?=$r['discount']>0?rcv_money($r['discount']):'—'?></td><td class="rcv-num"><?=rcv_money($r['base'])?></td><td class="rcv-num"><?=rcv_h(rcv_pct($r['percent']))?></td><td><?=$src?></td><td class="rcv-num"><strong><?=rcv_money($r['amount'])?></strong></td></tr>
<?php endforeach; ?>
<tr class="rcv-sub"><td colspan="6">Total de <?=rcv_h($s['name'])?></td><td class="rcv-num"><?=rcv_money($g['line'])?></td><td class="rcv-num"><?=$g['disc']>0?rcv_money($g['disc']):'—'?></td><td class="rcv-num"><?=rcv_money($g['base'])?></td><td></td><td></td><td class="rcv-num"><?=rcv_money($g['amount'])?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<div class="rcv-note">
  Base = valor do item menos a parte proporcional do desconto geral da O.S. (acréscimos não entram). O % vem do campo <b>Comissão (%)</b> do produto/serviço; em branco, vale o <b>Comissão do vendedor (%)</b> do cadastro da pessoa. "sem %" = nenhum dos dois informado.
  <?php if($osWithout>0): ?><br><b><?=(int)$osWithout?> item(ns)</b> de O.S. faturadas no período estão sem Vendedor/Técnico e não geram comissão.<?php endif; ?>
  <?php if(!$cols['items']): ?><br>Para gravar a comissão no faturamento (e o campo Comissão (%) aparecer no produto), aplique a atualização "Comissão por produto/serviço e por item da O.S. v1" no Atualizador do Banco.<?php elseif($liveCount>0): ?><br><?=(int)$liveCount?> item(ns) foram faturados antes desta atualização: a comissão deles é calculada com os percentuais atuais.<?php endif; ?>
</div></div>
<?php endif; ?>
<?php admin_footer(); ?>
