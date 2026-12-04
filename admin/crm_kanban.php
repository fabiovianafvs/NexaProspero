<?php
declare(strict_types=1);
require_once __DIR__.'/_bootstrap.php';
require_once __DIR__.'/_crm.php';
$cid=crm_company_id();$uid=crm_user_id();
if($_SERVER['REQUEST_METHOD']==='POST'){
  header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
  try{
    crm_csrf_check((string)($_POST['csrf']??''));
    $id=(int)($_POST['id']??0);$status=(int)($_POST['status_id']??0);
    if($id<1||$status<1)throw new RuntimeException('Seleção inválida.');
    $pdo->beginTransaction();
    $st=$pdo->prepare('SELECT a.status_id,a.state,a.lead_temperature,a.next_contact_date,a.responsible_user_id,s.name old_name FROM crm_attendances a LEFT JOIN crm_statuses s ON s.company_id=a.company_id AND s.id=a.status_id WHERE a.company_id=? AND a.id=? FOR UPDATE');
    $st->execute([$cid,$id]);$old=$st->fetch(PDO::FETCH_ASSOC);
    if(!$old)throw new RuntimeException('Atendimento não localizado.');
    $st=$pdo->prepare('SELECT name FROM crm_statuses WHERE company_id=? AND id=? AND active=1');$st->execute([$cid,$status]);$name=$st->fetchColumn();
    if(!$name)throw new RuntimeException('Status inexistente ou inativo.');
    $changed=(int)($old['status_id']??0)!==$status;
    if($changed){
      $pdo->prepare('UPDATE crm_attendances SET status_id=?,updated_at=NOW() WHERE company_id=? AND id=?')->execute([$status,$cid,$id]);
      $pdo->prepare('INSERT INTO crm_attendance_moves(company_id,attendance_id,movement_text,lead_temperature,state_result,next_contact_date,responsible_user_id,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,NOW())')
        ->execute([$cid,$id,'Kanban: mudança de status de '.((string)($old['old_name']??'Sem status')).' para '.$name.'.',(int)($old['lead_temperature']??20),(string)$old['state'],$old['next_contact_date'],$old['responsible_user_id'],$uid]);
    }
    $pdo->commit();echo json_encode(['ok'=>true,'name'=>$name,'changed'=>$changed]);
  }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();http_response_code(422);echo json_encode(['ok'=>false,'message'=>$e->getMessage()]);}
  exit;
}
// Kanban do CRM = janela por cima da lista de Atendimentos (admin/_crm_kanban.php), no mesmo
// formato do Kanban Delivery dos Pedidos. Aqui ficam só os dados (?ajax=1, só leitura) e a troca
// de status acima (POST). Abrir esta página (menu "Kanban") leva para a lista com o Kanban aberto.
if(($_GET['ajax']??'')==='1'){
  header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
  try{
    $statusIds=array_map(static fn($s)=>(int)$s['id'],crm_statuses($pdo,$cid,true));
    $tipo=(($_GET['tipo']??'')==='atendimento')?'atendimento':'proximo';
    $okDate=static function($v):string{$v=trim((string)$v);return(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$v,$m)&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]))?$v:'';};
    $de=$okDate($_GET['de']??'');$ate=$okDate($_GET['ate']??'');
    $dias=(int)($_GET['dias']??30);if(!in_array($dias,[0,7,30,90],true))$dias=30;
    $where=['a.company_id=?'];$params=[$cid];
    if($de!==''||$ate!==''){
      // Com período: vale para todas as colunas (pendentes e concluídos).
      $col=$tipo==='atendimento'?'DATE(a.created_at)':'a.next_contact_date';
      if($de!==''){$where[]=$col.'>=?';$params[]=$de;}
      if($ate!==''){$where[]=$col.'<=?';$params[]=$ate;}
    }elseif($dias>0){
      $where[]="(a.state='PENDENTE' OR COALESCE(a.closed_at,a.updated_at)>=?)";$params[]=date('Y-m-d 00:00:00',strtotime('-'.($dias-1).' days'));
    }else{
      $where[]="a.state='PENDENTE'";
    }
    $limit=800;
    $st=$pdo->prepare("SELECT a.id,a.customer_name,a.phone,a.request_text,a.status_id,a.lead_temperature,a.state,a.pending_reason,a.next_contact_date,a.created_at,a.closed_at,a.updated_at,a.responsible_user_id,u.name responsible_name,t.name service_type_name FROM crm_attendances a LEFT JOIN users u ON u.company_id=a.company_id AND u.id=a.responsible_user_id LEFT JOIN crm_service_types t ON t.company_id=a.company_id AND t.id=a.service_type_id WHERE ".implode(' AND ',$where)." ORDER BY CASE WHEN a.state='PENDENTE' THEN 0 ELSE 1 END, CASE WHEN a.state='PENDENTE' AND a.next_contact_date IS NULL THEN 1 ELSE 0 END, CASE WHEN a.state='PENDENTE' THEN a.next_contact_date END ASC, COALESCE(a.closed_at,a.updated_at) DESC, a.id DESC LIMIT ".($limit+1));
    $st->execute($params);$rows=$st->fetchAll(PDO::FETCH_ASSOC)?:[];
    $cut=count($rows)>$limit;if($cut)$rows=array_slice($rows,0,$limit);
    $br=static fn($d)=>($d&&($t=strtotime((string)$d)))?date('d/m/Y',$t):'';
    $out=[];
    foreach($rows as $r){
      $temp=crm_temperature_clamp($r['lead_temperature']??20);$sid=(int)($r['status_id']??0);$req=trim(preg_replace('/\s+/u',' ',(string)$r['request_text'])??'');
      $out[]=['id'=>(int)$r['id'],'nm'=>trim((string)$r['customer_name']),'ph'=>trim((string)$r['phone']),'st'=>$sid,'so'=>in_array($sid,$statusIds,true)?1:0,
        'sit'=>strtoupper((string)$r['state'])==='CONCLUIDO'?'CONCLUIDO':'PENDENTE','tp'=>$temp,'tl'=>crm_temperature_label($temp),'tc'=>crm_temperature_color($temp),
        'nx'=>$r['next_contact_date']?substr((string)$r['next_contact_date'],0,10):'','nxc'=>$br($r['next_contact_date']),
        'fc'=>strtoupper((string)$r['state'])==='CONCLUIDO'?$br($r['closed_at']?:$r['updated_at']):'','cr'=>$r['created_at']?date('d/m/Y H:i',strtotime((string)$r['created_at'])):'',
        'rid'=>(int)($r['responsible_user_id']??0),'rs'=>trim((string)($r['responsible_name']??'')),'ty'=>trim((string)($r['service_type_name']??'')),
        'pr'=>trim((string)$r['pending_reason']),'rq'=>mb_strimwidth($req,0,90,'…','UTF-8'),'rqf'=>mb_strimwidth($req,0,600,'…','UTF-8')];
    }
    echo json_encode(['ok'=>true,'itens'=>$out,'hoje'=>date('Y-m-d'),'agora'=>date('H:i'),'limite'=>$cut?$limit:0],JSON_UNESCAPED_UNICODE);
  }catch(Throwable $e){http_response_code(500);echo json_encode(['ok'=>false,'message'=>'Não foi possível carregar os atendimentos.']);}
  exit;
}
header('Location: crm_atendimentos.php?kanban=1',true,302);
exit;
