<?php
declare(strict_types=1);
/** Nexa Compras 1.8 — listas em rascunho, isoladas do fiscal, financeiro e estoque. */
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_chrome.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
if (function_exists('multi_company_feature_enabled') && multi_company_feature_enabled($pdo, (int)COMPANY_ID)) {
    $companyId = function_exists('multi_company_operational_company_id')
        ? (int) multi_company_operational_company_id($pdo, 'stock_read') : (int) COMPANY_ID;
    if ($companyId !== (int) COMPANY_ID && function_exists('multi_company_context_permission_allowed')
        && !multi_company_context_permission_allowed($pdo, 'produtos')) {
        http_response_code(403); exit('Sem permissão para a empresa selecionada.');
    }
} else $companyId=(int) COMPANY_ID;
$userId=function_exists('auth_user_id') ? (int)(auth_user_id() ?? 0) : (int)($_SESSION['user_id']??0);
if (!$userId) { http_response_code(403); exit('Sessão inválida.'); }
if (empty($_SESSION['compras_listas_csrf'])) $_SESSION['compras_listas_csrf']=bin2hex(random_bytes(24));
$csrf=(string)$_SESSION['compras_listas_csrf'];
function cl_h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function cl_ready(PDO $pdo): bool {
    try {$pdo->query('SELECT id FROM compras_listas LIMIT 0');$pdo->query('SELECT id FROM compras_lista_itens LIMIT 0');return true;}
    catch(Throwable $e){return false;}
}
$ready=cl_ready($pdo);
// Pedido da obra pelo WhatsApp (agente de IA): centro de custo, origem e itens não cadastrados.
if (is_file(__DIR__.'/../config/ia_compras_obra.php')) require_once __DIR__.'/../config/ia_compras_obra.php';
$icoReady=function_exists('ico_ready') && ico_ready($pdo);
/** Etapas do andamento da lista (ordem = andamento). */
function cl_stages(): array {
    return [
        'lista'=>['Lista criada','#64748b','#f1f5f9'],
        'cotacao'=>['Em cotação','#0369a1','#e0f2fe'],
        'fornecedores'=>['Fornecedores incluídos','#4338ca','#e0e7ff'],
        'incompletos'=>['Preços incompletos','#b45309','#fef3c7'],
        'precos'=>['Preços preenchidos','#0f766e','#ccfbf1'],
        'pedido'=>['Pedido gerado','#1d4ed8','#dbeafe'],
        'aprovado'=>['Pedido aprovado','#15803d','#dcfce7'],
        'parcial'=>['Recebimento parcial','#c2410c','#ffedd5'],
        'recebido'=>['Recebido','#166534','#bbf7d0'],
    ];
}
/** Andamento de cada lista (cotação → fornecedores → preços → pedidos → recebimento), só leitura e só da empresa. */
function cl_progress(PDO $pdo, int $cid, array $lists): array {
    $out=[];$items=[];
    foreach($lists as $l){$out[(int)$l['id']]=['key'=>'lista','detail'=>''];$items[(int)$l['id']]=(int)$l['itens'];}
    if(!$out) return $out;
    $ids=array_keys($out);$in=implode(',',array_fill(0,count($ids),'?'));
    $q=static function(string $sql,array $args) use($pdo):array{try{$s=$pdo->prepare($sql);$s->execute($args);return $s->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){return [];}};
    $cot=[];
    foreach($q("SELECT lista_id,COUNT(*) n FROM compras_cotacoes WHERE company_id=? AND lista_id IN ($in) GROUP BY lista_id",array_merge([$cid],$ids)) as $r) $cot[(int)$r['lista_id']]=(int)$r['n'];
    if(!$cot) return $out;
    $forn=[];
    foreach($q("SELECT c.lista_id,COUNT(DISTINCT f.nome) n FROM compras_cotacao_fornecedores f JOIN compras_cotacoes c ON c.id=f.cotacao_id AND c.company_id=f.company_id
                WHERE f.company_id=? AND c.lista_id IN ($in) GROUP BY c.lista_id",array_merge([$cid],$ids)) as $r) $forn[(int)$r['lista_id']]=(int)$r['n'];
    $price=[];
    foreach($q("SELECT c.lista_id,COUNT(DISTINCT o.lista_item_id) itens,COUNT(DISTINCT o.fornecedor_nome) forn FROM compras_cotacao_ofertas o
                JOIN compras_cotacoes c ON c.id=o.cotacao_id AND c.company_id=o.company_id
                WHERE o.company_id=? AND o.preco_unitario>0 AND c.lista_id IN ($in) GROUP BY c.lista_id",array_merge([$cid],$ids)) as $r) $price[(int)$r['lista_id']]=$r;
    $ped=[];$pedIds=[];
    foreach($q("SELECT c.lista_id,p.id,p.status FROM compras_pedidos p JOIN compras_cotacoes c ON c.id=p.cotacao_id AND c.company_id=p.company_id
                WHERE p.company_id=? AND c.lista_id IN ($in) AND p.status NOT IN ('cancelado','cancelada')",array_merge([$cid],$ids)) as $r){
        $ped[(int)$r['lista_id']][(int)$r['id']]=strtolower((string)$r['status']);$pedIds[]=(int)$r['id'];
    }
    $rec=[];
    if($pedIds){
        $pin=implode(',',array_fill(0,count($pedIds),'?'));
        foreach($q("SELECT pi.pedido_id,COUNT(*) itens,SUM(CASE WHEN COALESCE(r.q,0)+0.0005>=pi.quantidade THEN 1 ELSE 0 END) completos,SUM(CASE WHEN COALESCE(r.q,0)>0 THEN 1 ELSE 0 END) com_receb
                    FROM compras_pedido_itens pi
                    LEFT JOIN (SELECT pedido_item_id,SUM(quantidade) q FROM compras_pedido_recebimentos WHERE company_id=? AND pedido_id IN ($pin) GROUP BY pedido_item_id) r ON r.pedido_item_id=pi.id
                    WHERE pi.company_id=? AND pi.pedido_id IN ($pin) GROUP BY pi.pedido_id",array_merge([$cid],$pedIds,[$cid],$pedIds)) as $r) $rec[(int)$r['pedido_id']]=$r;
    }
    foreach($out as $id=>&$o){
        if(empty($cot[$id])) continue;
        if(!empty($ped[$id])){
            $n=count($ped[$id]);$aprov=0;$itens=0;$comp=0;$algum=0;
            foreach($ped[$id] as $pid=>$st){
                if(in_array($st,['aprovado','finalizado'],true))$aprov++;
                if(isset($rec[$pid])){$itens+=(int)$rec[$pid]['itens'];$comp+=(int)$rec[$pid]['completos'];$algum+=(int)$rec[$pid]['com_receb'];}
            }
            $txt=$n===1?'1 pedido':$n.' pedidos';
            if($itens>0&&$comp>=$itens) $o=['key'=>'recebido','detail'=>$txt.' · tudo recebido'];
            elseif($algum>0) $o=['key'=>'parcial','detail'=>$txt.' · '.$comp.' de '.$itens.' itens recebidos'];
            elseif($aprov===$n) $o=['key'=>'aprovado','detail'=>$txt.($n>1?' aprovados':' aprovado')];
            else $o=['key'=>'pedido','detail'=>$txt.($aprov?' · '.$aprov.' aprovado'.($aprov>1?'s':''):' · aguardando aprovação')];
            continue;
        }
        $nf=max((int)($forn[$id]??0),(int)($price[$id]['forn']??0));
        $comPreco=(int)($price[$id]['itens']??0);$tot=$items[$id];
        $fTxt=$nf===1?'1 fornecedor':$nf.' fornecedores';
        if($comPreco>0&&$comPreco>=$tot) $o=['key'=>'precos','detail'=>$fTxt.' · todos os itens com preço'];
        elseif($comPreco>0) $o=['key'=>'incompletos','detail'=>$comPreco.' de '.$tot.' itens com preço'];
        elseif($nf>0) $o=['key'=>'fornecedores','detail'=>$fTxt.' · sem preços'];
        else $o=['key'=>'cotacao','detail'=>'sem fornecedores'];
    }
    unset($o);
    return $out;
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!$ready) throw new RuntimeException('A migration de Compras 1.8 ainda não foi aplicada.');
        if (!hash_equals($csrf,(string)($_POST['csrf']??''))) throw new RuntimeException('Sessão expirada. Atualize a página.');
        $action=(string)($_POST['action']??'');
        if ($action==='create' || $action==='add_items') {
            $name=mb_substr(trim((string)($_POST['nome']??'Lista de compras')),0,120);
            if ($name==='') $name='Lista de compras';
            $raw=json_decode((string)($_POST['itens']??'[]'),true);
            if (!is_array($raw)||!count($raw)||count($raw)>1000) throw new RuntimeException('Selecione entre 1 e 1.000 itens.');
            $items=[];
            foreach ($raw as $it) {
                if (!is_array($it)) throw new RuntimeException('Item inválido.');
                $pid=filter_var($it['produto_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $q=$it['quantidade']??null;
                if (!$pid || !is_scalar($q) || !preg_match('/^\d{1,9}(?:\.\d{1,3})?$/',(string)$q)
                  || (float)$q<=0 || (float)$q>999999999) throw new RuntimeException('Produto ou quantidade inválida.');
                if (isset($items[(int)$pid])) throw new RuntimeException('Há produtos repetidos na seleção.');
                $items[(int)$pid]=number_format((float)$q,3,'.','');
            }
            $ids=array_keys($items);$placeholders=implode(',',array_fill(0,count($ids),'?'));
            // Verifica TODOS os produtos na empresa operacional; nomes/códigos enviados pelo navegador nunca são confiáveis.
            $s=$pdo->prepare("SELECT id FROM produtos WHERE company_id=? AND id IN ($placeholders)");
            $s->execute(array_merge([$companyId],$ids));
            if (count($s->fetchAll(PDO::FETCH_COLUMN))!==count($ids)) throw new RuntimeException('Produto não encontrado nesta empresa.');
            if ($action==='add_items') {
                // Incluir numa lista existente (só em rascunho, da mesma empresa): produto novo entra; o que já está na lista soma a quantidade.
                $listId=filter_var($_POST['lista_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if (!$listId) throw new RuntimeException('Escolha a lista.');
                $added=0;$updated=0;
                $pdo->beginTransaction();
                try {
                    $s=$pdo->prepare("SELECT id FROM compras_listas WHERE id=? AND company_id=? AND status='rascunho' FOR UPDATE");
                    $s->execute([$listId,$companyId]);
                    if (!$s->fetchColumn()) throw new RuntimeException('A lista escolhida não está mais em rascunho (ou não pertence a esta empresa).');
                    $sel=$pdo->prepare('SELECT id,quantidade FROM compras_lista_itens WHERE lista_id=? AND company_id=? AND produto_id=? LIMIT 1');
                    $upd=$pdo->prepare('UPDATE compras_lista_itens SET quantidade=?,updated_at=NOW() WHERE id=? AND company_id=?');
                    $ins=$pdo->prepare('INSERT INTO compras_lista_itens (lista_id,company_id,produto_id,quantidade,created_at,updated_at) VALUES (?,?,?,?,NOW(),NOW())');
                    foreach ($items as $pid=>$q) {
                        $sel->execute([$listId,$companyId,$pid]);$cur=$sel->fetch(PDO::FETCH_ASSOC);
                        if ($cur) {
                            $sum=round((float)$cur['quantidade']+(float)$q,3);
                            if ($sum>999999999) throw new RuntimeException('Quantidade total muito alta para um produto da lista.');
                            $upd->execute([number_format($sum,3,'.',''),(int)$cur['id'],$companyId]);$updated++;
                        } else { $ins->execute([$listId,$companyId,$pid,$q]);$added++; }
                    }
                    $pdo->prepare('UPDATE compras_listas SET updated_at=NOW() WHERE id=? AND company_id=?')->execute([$listId,$companyId]);
                    $pdo->commit();
                } catch(Throwable $e) {if ($pdo->inTransaction())$pdo->rollBack();throw $e;}
                echo json_encode(['ok'=>true,'id'=>(int)$listId,'added'=>$added,'updated'=>$updated],JSON_UNESCAPED_UNICODE);exit;
            }
            $pdo->beginTransaction();
            try {
                $s=$pdo->prepare("INSERT INTO compras_listas (company_id,nome,status,created_by,created_at,updated_at) VALUES (?,?,'rascunho',?,NOW(),NOW())");
                $s->execute([$companyId,$name,$userId]);$listId=(int)$pdo->lastInsertId();
                $s=$pdo->prepare('INSERT INTO compras_lista_itens (lista_id,company_id,produto_id,quantidade,created_at,updated_at) VALUES (?,?,?,?,NOW(),NOW())');
                foreach ($items as $pid=>$q) $s->execute([$listId,$companyId,$pid,$q]);
                $pdo->commit();
            } catch(Throwable $e) {if ($pdo->inTransaction())$pdo->rollBack();throw $e;}
            echo json_encode(['ok'=>true,'id'=>$listId],JSON_UNESCAPED_UNICODE);exit;
        }
        if ($action==='ensure_quote') {
            $listId=filter_var($_POST['lista_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$listId) throw new RuntimeException('Lista inválida.');
            $pdo->beginTransaction();
            try {
                $s=$pdo->prepare('SELECT id,nome,status FROM compras_listas WHERE id=? AND company_id=? FOR UPDATE');
                $s->execute([$listId,$companyId]);$list=$s->fetch(PDO::FETCH_ASSOC);
                if (!$list) throw new RuntimeException('Lista não pertence à empresa selecionada.');
                $s=$pdo->prepare('SELECT id FROM compras_cotacoes WHERE lista_id=? AND company_id=? ORDER BY id DESC LIMIT 1');
                $s->execute([$listId,$companyId]);$quoteId=(int)$s->fetchColumn();
                if (!$quoteId) {
                    if ((string)$list['status'] !== 'rascunho') throw new RuntimeException('A lista não está disponível para iniciar cotação.');
                    if ($icoReady && ($np=ico_pendentes_count($pdo,$companyId,(int)$listId))>0) throw new RuntimeException('Vincule a um produto ou descarte '.($np===1?'o item não cadastrado':'os '.$np.' itens não cadastrados').' (vindos do WhatsApp) antes de cotar.');
                    $s=$pdo->prepare('SELECT COUNT(*) FROM compras_lista_itens WHERE lista_id=? AND company_id=?');
                    $s->execute([$listId,$companyId]);
                    if (!(int)$s->fetchColumn()) throw new RuntimeException('Inclua produtos antes de cotar.');
                    $title=mb_substr('Cotação — '.(string)$list['nome'],0,150);
                    $s=$pdo->prepare("INSERT INTO compras_cotacoes(company_id,lista_id,titulo,status,created_by,created_at,updated_at) VALUES (?,?,?,'rascunho',?,NOW(),NOW())");
                    $s->execute([$companyId,$listId,$title,$userId]);$quoteId=(int)$pdo->lastInsertId();
                }
                $pdo->commit();
            } catch(Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();throw $e;}
            echo json_encode(['ok'=>true,'id'=>$quoteId],JSON_UNESCAPED_UNICODE);exit;
        }
        if ($action==='update_quantity' || $action==='remove_item') {
            $listId=filter_var($_POST['lista_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $pid=filter_var($_POST['produto_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$listId||!$pid) throw new RuntimeException('Identificação inválida.');
            $s=$pdo->prepare("SELECT id FROM compras_listas WHERE id=? AND company_id=? AND status='rascunho'");$s->execute([$listId,$companyId]);
            if (!$s->fetchColumn()) throw new RuntimeException('Lista indisponível para edição.');
            if ($action==='remove_item') {
                $s=$pdo->prepare('DELETE FROM compras_lista_itens WHERE lista_id=? AND company_id=? AND produto_id=?');$s->execute([$listId,$companyId,$pid]);
            } else {
                $q=(string)($_POST['quantidade']??'');
                if (!preg_match('/^\d{1,9}(?:\.\d{1,3})?$/',$q)||(float)$q<=0)throw new RuntimeException('Quantidade inválida.');
                $s=$pdo->prepare('UPDATE compras_lista_itens SET quantidade=?,updated_at=NOW() WHERE lista_id=? AND company_id=? AND produto_id=?');
                $s->execute([number_format((float)$q,3,'.',''),$listId,$companyId,$pid]);
            }
            echo json_encode(['ok'=>true]);exit;
        }
        throw new RuntimeException('Operação não permitida.');
    } catch(Throwable $e) {http_response_code(422);echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);exit;}
}
$selectedId=max(0,(int)($_GET['id']??0));
// Compatibilidade com links existentes do Assistente e de versões anteriores.
if ($selectedId > 0) {
    header('Location: compras_lista_editar.php?id='.$selectedId, true, 302);
    exit;
}
$nomeFiltro=trim((string)($_GET['nome']??''));
if (mb_strlen($nomeFiltro)>120) $nomeFiltro=mb_substr($nomeFiltro,0,120);
$inicio=(string)($_GET['inicio']??'');
$fim=(string)($_GET['fim']??'');
$validDate=static function(string $d):bool {
    if ($d==='') return true;
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$d);
    return $dt !== false && $dt->format('Y-m-d')===$d;
};
if (!$validDate($inicio)) $inicio='';
if (!$validDate($fim)) $fim='';
if ($inicio!=='' && $fim!=='' && $inicio>$fim) { $tmp=$inicio; $inicio=$fim; $fim=$tmp; }
$stages=cl_stages();
$stFilter=[];
if (isset($_GET['st']) && is_array($_GET['st'])) foreach($_GET['st'] as $k){$k=(string)$k;if(isset($stages[$k])&&!in_array($k,$stFilter,true))$stFilter[]=$k;}
if (count($stFilter)===count($stages)) $stFilter=[];
$lists=[];$progress=[];$stCount=[];$icoInfo=[];
if ($ready) {
    $where=['l.company_id=?'];$args=[$companyId];
    if ($inicio!=='') {$where[]='l.created_at >= ?';$args[]=$inicio.' 00:00:00';}
    if ($fim!=='') {$where[]='l.created_at < DATE_ADD(?, INTERVAL 1 DAY)';$args[]=$fim;}
    if ($nomeFiltro!=='') {
        $where[]="l.nome LIKE ? ESCAPE '!'";
        $args[]='%'.str_replace(['!','%','_'],['!!','!%','!_'],$nomeFiltro).'%';
    }
    // Com filtro de andamento lê mais listas, filtra e mostra até 200.
    $sql='SELECT l.id,l.nome,l.status,l.created_at,l.updated_at,COUNT(i.id) itens
          FROM compras_listas l LEFT JOIN compras_lista_itens i ON i.lista_id=l.id AND i.company_id=l.company_id
          WHERE '.implode(' AND ',$where).'
          GROUP BY l.id,l.nome,l.status,l.created_at,l.updated_at
          ORDER BY l.id DESC LIMIT '.($stFilter?1000:200);
    $stmt=$pdo->prepare($sql);$stmt->execute($args);$lists=$stmt->fetchAll(PDO::FETCH_ASSOC);
    $progress=cl_progress($pdo,$companyId,$lists);
    $icoInfo=$icoReady?ico_lista_info($pdo,$companyId,array_column($lists,'id')):[];
    foreach($progress as $p)$stCount[$p['key']]=($stCount[$p['key']]??0)+1;
    if($stFilter){
        $lists=array_values(array_filter($lists,static fn($l)=>in_array($progress[(int)$l['id']]['key']??'lista',$stFilter,true)));
        $lists=array_slice($lists,0,200);
    }
}
require_once __DIR__.'/_compras_ui.php';compras_ui_topbar('Listas de Compras','produtos');
?>
<style>
.cl-wrap{font-family:inherit;font-size:inherit;margin:18px auto;width:calc(100% - 32px);max-width:none;color:#1d355b}
.cl-wrap h1{color:#09245d}.cl-box{background:#fff;border:1px solid #dce6f3;border-radius:10px;padding:16px;margin:14px 0}
.cl-filters{display:flex;align-items:end;flex-wrap:wrap;gap:12px}.cl-field{display:flex;flex-direction:column;gap:5px}
.cl-field label{font-size:13px;color:#294974;font-weight:600}.cl-field input{font:inherit;border:1px solid #c4d3e8;border-radius:6px;padding:8px 10px;min-height:38px}
.cl-btn{font:inherit;border:0;background:#1557ba;color:#fff;border-radius:7px;padding:9px 16px;cursor:pointer;min-height:38px}
.cl-secondary{color:#1557ba;text-decoration:none;padding:8px}.cl-scroll{width:100%;overflow:auto}
.cl-wrap table{border-collapse:collapse;width:100%;font-size:13px}.cl-wrap th{background:#edf4fd;color:#193c76;text-align:left}
.cl-wrap td,.cl-wrap th{padding:10px;border-bottom:1px solid #e2e8f0}.cl-wrap a{color:#1254b5}
.cl-actions{white-space:nowrap}
/* Andamento da lista */
.cl-st{display:inline-flex;align-items:center;gap:5px;border-radius:999px;padding:2px 9px;font-size:12px;font-weight:700;white-space:nowrap;line-height:1.5}
.cl-st::before{content:"";width:7px;height:7px;border-radius:50%;background:currentColor}
.cl-st-det{display:block;font-size:11.5px;color:#64748b;margin-top:2px;white-space:nowrap}
/* Título do grid e botão Colunas na mesma linha */
.cl-grid-box{position:relative}.cmp.cmp.cmp .cl-grid-box h2{margin:0 0 6px;line-height:32px}
.cl-grid-box .ntg-auto-bar{position:absolute;top:var(--cl-pad,10px);right:16px;margin:0!important;z-index:5}
/* Filtro de andamento (várias escolhas) */
.cl-ms{position:relative}
.cl-ms>summary{list-style:none;display:flex;align-items:center;justify-content:space-between;gap:10px;min-height:38px;min-width:200px;max-width:260px;box-sizing:border-box;border:1px solid #c4d3e8;border-radius:6px;padding:6px 10px;background:#fff;color:#0f172a;font-size:13px;cursor:pointer;white-space:nowrap}
.cl-ms>summary span:first-child{overflow:hidden;text-overflow:ellipsis}.cl-ms>summary::-webkit-details-marker{display:none}
.cl-ms-panel{position:absolute;z-index:60;top:calc(100% + 4px);left:0;width:290px;background:#fff;border:1px solid #cbd5e1;border-radius:10px;box-shadow:0 14px 34px #0f172a2b;padding:8px}
.cl-ms-tools{display:flex;gap:6px;margin-bottom:6px;flex-wrap:wrap}
.cmp.cmp.cmp.cmp .cl-ms-tools button{background:#fff;color:#1e293b;border:1px solid #b8c5d3;min-height:28px;padding:0 9px;font-size:12px}
.cmp.cmp.cmp.cmp .cl-ms-panel label{display:flex;flex-direction:row;justify-content:flex-start;gap:7px;align-items:center;font-weight:600;color:#1e293b;font-size:12.5px;padding:4px 3px;margin:0;border-radius:6px;cursor:pointer}
.cmp.cmp.cmp.cmp .cl-ms-panel label:hover{background:#f1f5f9}
.cl-ms-panel input[type=checkbox]{width:15px;height:15px;flex:0 0 15px;margin:0}
.cl-ms-panel .cl-n{margin-left:auto;color:#64748b;font-weight:600;font-size:12px}
@media print{.cl-st{border:1px solid currentColor;padding:0 5px;font-size:7pt}.cl-st::before{display:none}.cl-st-det{font-size:6.5pt}}
</style>
<div class="cl-wrap cmp">
<h1>Listas de Compras</h1>
<p><a href="compras_assistente.php">← Assistente de Compras / Nova lista</a><a href="#" onclick="window.print();return false">🖨 Imprimir</a></p>
<?php if(!$ready):?>
<div class="cl-box" role="alert">A estrutura do banco ainda não foi atualizada. Aplique a migration Compras 1.8 no Atualizador do Banco.</div>
<?php else: ?>
<div class="cl-box">
<form method="get" class="cl-filters" action="compras_listas.php">
 <div class="cl-field"><label for="cl-inicio">Data inicial</label><input type="date" id="cl-inicio" name="inicio" value="<?=cl_h($inicio)?>"></div>
 <div class="cl-field"><label for="cl-fim">Data final</label><input type="date" id="cl-fim" name="fim" value="<?=cl_h($fim)?>"></div>
 <div class="cl-field" style="flex:1;min-width:220px"><label for="cl-nome">Nome da lista</label><input type="search" id="cl-nome" name="nome" placeholder="Pesquisar pelo nome" value="<?=cl_h($nomeFiltro)?>"></div>
 <div class="cl-field"><label>Andamento</label>
  <details class="cl-ms" id="cl-st"><summary><span data-ms-label><?php $nSt=count($stFilter); echo $nSt? cl_h($nSt===1?$stages[$stFilter[0]][0]:$nSt.' andamentos') : 'Todos os andamentos'; ?></span><span aria-hidden="true">▾</span></summary>
   <div class="cl-ms-panel">
    <div class="cl-ms-tools"><button type="button" data-ms-all>Todos</button><button type="button" data-ms-nopedido title="Só as listas que ainda não viraram pedido">Sem pedido</button><button type="button" data-ms-pedido title="Só as listas que já viraram pedido">Com pedido</button></div>
    <?php foreach($stages as $k=>$st):?><label><input type="checkbox" name="st[]" value="<?=cl_h($k)?>" data-pre="<?=in_array($k,['lista','cotacao','fornecedores','incompletos','precos'],true)?'1':'0'?>"<?=in_array($k,$stFilter,true)?' checked':''?>><span class="cl-st" style="color:<?=$st[1]?>;background:<?=$st[2]?>"><?=cl_h($st[0])?></span><span class="cl-n"><?= (int)($stCount[$k]??0)?></span></label><?php endforeach;?>
   </div>
  </details>
 </div>
 <button class="cl-btn" type="submit">Filtrar</button><a class="cl-secondary" href="compras_listas.php">Limpar</a>
</form>
</div>
<div class="cl-box cl-grid-box"><h2>Listas existentes</h2>
<?php require_once __DIR__.'/../config/grid_preferences.php'; echo nexa_grid_assets(); ?><div class="cl-scroll"><table<?=nexa_grid_auto_attrs($pdo,'auto_compras_listas')?>><thead><tr><th>Nº</th><th>Nome</th><th>Andamento</th><th>Itens</th><th>Criação</th><th>Ações</th></tr></thead><tbody>
<?php foreach($lists as $l):?><tr>
<?php $pg=$progress[(int)$l['id']]??['key'=>'lista','detail'=>''];$st=$stages[$pg['key']];$ts=strtotime((string)$l['created_at']);?>
<td><?= (int)$l['id']?></td><td><?=cl_h($l['nome'])?><?php $ii=$icoInfo[(int)$l['id']]??null; if($ii):?><?php if((int)$ii['cost_center_id']>0):?><small class="cl-st-det">🏗️ <?=cl_h($ii['centro']?:'#'.(int)$ii['cost_center_id'])?></small><?php endif;?><?php if((string)$ii['origem']==='WHATSAPP'):?><small class="cl-st-det" title="<?=cl_h($ii['origem_info'])?>">📱 pedido pelo WhatsApp</small><?php endif;?><?php if((int)$ii['pendentes']>0):?><small class="cl-st-det" style="color:#b45309;font-weight:700">⚠️ <?= (int)$ii['pendentes']?> não cadastrado<?= (int)$ii['pendentes']>1?'s':''?></small><?php endif;?><?php endif;?></td>
<td><span class="cl-st" style="color:<?=$st[1]?>;background:<?=$st[2]?>"><?=cl_h($st[0])?></span><?php if($pg['detail']!==''):?><small class="cl-st-det"><?=cl_h($pg['detail'])?></small><?php endif;?></td>
<td><?= (int)$l['itens']?></td>
<td><?=$ts?cl_h(date('d/m/Y H:i',$ts)):''?></td><td class="cl-actions"><a href="compras_lista_editar.php?id=<?= (int)$l['id']?>">Visualizar</a> <a href="compras_lista_enviar.php?lista=<?= (int)$l['id']?>&amp;canal=pdf" target="_blank" rel="noopener" title="Imprimir a lista (PDF)">Imprimir</a> <a href="compras_lista_enviar.php?lista=<?= (int)$l['id']?>&amp;canal=email&amp;voltar=listas" title="Enviar a lista por e-mail">E-mail</a> <a href="compras_lista_enviar.php?lista=<?= (int)$l['id']?>&amp;canal=whatsapp&amp;voltar=listas" title="Enviar a lista por WhatsApp">WhatsApp</a></td>
</tr><?php endforeach;?>
<?php if(!$lists):?><tr><td colspan="6">Nenhuma lista encontrada para os filtros informados.</td></tr><?php endif;?></tbody></table></div>
</div>
<?php endif;?></div>
<script>
(()=>{
  const box=document.getElementById('cl-st');if(!box)return;
  const label=box.querySelector('[data-ms-label]'),all=()=>[...box.querySelectorAll('input[type=checkbox]')];
  const refresh=()=>{const c=all().filter(i=>i.checked);label.textContent=(!c.length||c.length===all().length)?'Todos os andamentos':(c.length===1?c[0].closest('label').querySelector('.cl-st').textContent:c.length+' andamentos')};
  box.addEventListener('change',refresh);
  box.querySelector('[data-ms-all]').addEventListener('click',()=>{all().forEach(i=>i.checked=false);refresh()});
  box.querySelector('[data-ms-nopedido]').addEventListener('click',()=>{all().forEach(i=>i.checked=i.dataset.pre==='1');refresh()});
  box.querySelector('[data-ms-pedido]').addEventListener('click',()=>{all().forEach(i=>i.checked=i.dataset.pre!=='1');refresh()});
  document.addEventListener('click',e=>{if(box.open&&!box.contains(e.target))box.open=false});
})();
</script>
<?php admin_footer(); ?>
