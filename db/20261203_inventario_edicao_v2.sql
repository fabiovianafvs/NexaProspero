-- Inventário de estoque v2: correção da QUANTIDADE (além do custo) e liberação dos inventários antigos para edição.
--   fiscal_inventory_items.original_quantity = quantidade gerada (preenchida na 1ª correção; voltar ao valor gerado limpa).
--   Inventários gravados antes da v1 nunca passaram pelo botão Finalizar (finalized_at vazio) e ficaram como FINALIZADO
--   pelo padrão da coluna: voltam para EM_EDICAO, para o custo e a quantidade poderem ser corrigidos.
--   Continuam FINALIZADO: os finalizados pelo botão (finalized_at preenchido), os do fechamento contábil
--   (origem FECHAMENTO ou ligados a um fechamento em accounting_closures.inventory_id).
-- Idempotente: só cria a coluna se faltar; a liberação só mexe em quem nunca foi finalizado pelo botão.
SET NAMES utf8mb4;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventory_items' AND column_name='original_quantity')=0,
  'ALTER TABLE `fiscal_inventory_items` ADD COLUMN `original_quantity` DECIMAL(18,4) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

-- Só roda se a v1 já criou as colunas (status, finalized_at, generated_origin).
SET @nexa_has_v1 := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventories' AND column_name IN ('status','finalized_at','generated_origin'));
SET @nexa_has_closure := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='accounting_closures' AND column_name='inventory_id');
SET @nexa_sql := IF(@nexa_has_v1 < 3, 'DO 0',
  IF(@nexa_has_closure > 0,
    'UPDATE `fiscal_inventories` f SET f.`status`=''EM_EDICAO'' WHERE f.`status`=''FINALIZADO'' AND f.`finalized_at` IS NULL AND COALESCE(f.`generated_origin`,'''')<>''FECHAMENTO'' AND NOT EXISTS (SELECT 1 FROM `accounting_closures` c WHERE c.`company_id`=f.`company_id` AND c.`inventory_id`=f.`id`)',
    'UPDATE `fiscal_inventories` f SET f.`status`=''EM_EDICAO'' WHERE f.`status`=''FINALIZADO'' AND f.`finalized_at` IS NULL AND COALESCE(f.`generated_origin`,'''')<>''FECHAMENTO'''));
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
