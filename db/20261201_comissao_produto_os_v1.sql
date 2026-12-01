-- Comissão por produto/serviço e comissão por item da O.S. (relatório Comissão de vendedores).
-- produtos.commission_percent: % de comissão do produto/serviço. Vazio (NULL) = usa o % do vendedor/técnico (Pessoas).
-- os_order_items.commission_*: comissão do item gravada no faturamento da O.S. (base, %, valor e de onde veio o %),
-- para mudanças futuras de percentual não alterarem O.S. já faturadas.
-- Idempotente: cada coluna só é criada se ainda não existir.
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='produtos')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='produtos' AND column_name='commission_percent')=0,
  'ALTER TABLE `produtos` ADD COLUMN `commission_percent` DECIMAL(6,2) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='os_order_items')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='os_order_items' AND column_name='commission_percent')=0,
  'ALTER TABLE `os_order_items` ADD COLUMN `commission_percent` DECIMAL(6,2) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='os_order_items')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='os_order_items' AND column_name='commission_base')=0,
  'ALTER TABLE `os_order_items` ADD COLUMN `commission_base` DECIMAL(15,2) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='os_order_items')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='os_order_items' AND column_name='commission_amount')=0,
  'ALTER TABLE `os_order_items` ADD COLUMN `commission_amount` DECIMAL(15,2) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='os_order_items')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='os_order_items' AND column_name='commission_source')=0,
  'ALTER TABLE `os_order_items` ADD COLUMN `commission_source` VARCHAR(12) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='os_order_items')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='os_order_items' AND column_name='commission_at')=0,
  'ALTER TABLE `os_order_items` ADD COLUMN `commission_at` DATETIME NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
