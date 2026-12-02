-- Rotinas e Tarefas V4 (módulo do SaaS rotinas_tarefas): regras do Nexa Brain (module_code 'tarefas').
-- Instala as regras na Central de Ações do Brain. Elas só detectam alguma coisa quando a empresa tem
-- o módulo Rotinas e Tarefas ligado; com o módulo desligado ficam escondidas da empresa.
-- Só roda se a Central de Ações já estiver instalada (tabela brain_rules); senão não faz nada.
-- Não cria nem altera tabelas.

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'brain_rules') = 0, 'SELECT 1',
  'INSERT INTO brain_rules (company_id,rule_code,module_code,name,description,default_severity,default_settings,action_url,recommendation,is_active,created_at,updated_at) VALUES
     (0,''TAREFAS_ATRASADAS'',''tarefas'',''Tarefas atrasadas'',''Pessoas (ou setores) com tarefas que passaram do prazo e ainda não foram concluídas.'',''warning'',''{"hours":1,"max_alerts":30}'',''tarefas_quadro.php?prazo=atrasadas'',''Converse com o responsável: conclua, passe para outra pessoa ou ajuste o prazo. Atraso repetido indica sobrecarga ou falta de clareza na tarefa.'',1,NOW(),NOW()),
     (0,''TAREFAS_ROTINA_NAO_FEITA'',''tarefas'',''Rotina não feita'',''Rotinas (abertura, fechamento, limpeza, conferências) que passaram do dia sem ser concluídas várias vezes no período.'',''high'',''{"days":7,"min_count":2,"max_alerts":30}'',''tarefas_rotinas.php'',''Reforce a rotina com a equipe, confira se o horário e o responsável estão certos e, se preciso, simplifique o checklist.'',1,NOW(),NOW()),
     (0,''TAREFAS_SEM_RESPONSAVEL'',''tarefas'',''Tarefas de setor sem ninguém pegar'',''Tarefas passadas para um setor que ninguém começou depois de algumas horas.'',''warning'',''{"hours":4}'',''tarefas_quadro.php?responsavel=sem'',''Defina quem vai fazer: passe a tarefa para uma pessoa ou combine com o setor quem pega as tarefas.'',1,NOW(),NOW()),
     (0,''TAREFAS_CUMPRIMENTO_BAIXO'',''tarefas'',''Cumprimento baixo de tarefas'',''Pessoas que concluíram no prazo menos tarefas que a meta no período (rotinas não feitas contam como fora do prazo).'',''warning'',''{"days":30,"min_pct":70,"min_tasks":5,"max_alerts":30}'',''tarefas_quadro.php'',''Faça uma conversa de acompanhamento: entenda o motivo (excesso de tarefas, prazos curtos, falta de treinamento) e combine um plano.'',1,NOW(),NOW())
   ON DUPLICATE KEY UPDATE module_code=VALUES(module_code),name=VALUES(name),description=VALUES(description),default_severity=VALUES(default_severity),default_settings=VALUES(default_settings),action_url=VALUES(action_url),recommendation=VALUES(recommendation),is_active=1,updated_at=NOW()');
PREPARE nexa_stmt FROM @nexa_sql; EXECUTE nexa_stmt; DEALLOCATE PREPARE nexa_stmt;
