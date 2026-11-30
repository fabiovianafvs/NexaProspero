-- Impressão automática do Delivery v1: permite que a fila de impressão da cozinha
-- (comanda_print_jobs, a mesma lida pelo Agente de Impressão do Windows) também
-- receba pedidos do Catálogo de Pedidos. Acrescenta o campo pedido_id (pedido do
-- catálogo) e um índice. Não altera nenhum trabalho de impressão existente.
-- Idempotente: pode ser aplicado mais de uma vez. Se a fila ainda não existir
-- (empresa sem Comandas), nada é feito.

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='comanda_print_jobs')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='comanda_print_jobs' AND column_name='pedido_id')=0,
  'ALTER TABLE `comanda_print_jobs` ADD COLUMN `pedido_id` BIGINT NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='comanda_print_jobs' AND column_name='pedido_id')=1
  AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='comanda_print_jobs' AND index_name='idx_comanda_print_pedido')=0,
  'ALTER TABLE `comanda_print_jobs` ADD INDEX `idx_comanda_print_pedido` (`company_id`, `pedido_id`)',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
