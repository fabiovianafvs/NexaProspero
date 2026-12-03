-- Inventário de estoque: edição do custo antes de finalizar e o mesmo inventário na Central do Contador.
-- Relatórios fiscais > Inventário (Nexa) e Central do Contador > Inventário usam as MESMAS tabelas:
-- o inventário gerado de um lado aparece do outro.
--   fiscal_inventories: nome, situação (EM_EDICAO = custos podem ser corrigidos; FINALIZADO = só consultar,
--   imprimir ou excluir), quem gerou (nome, origem NEXA/CONTADOR/FECHAMENTO, contador) e quem finalizou.
--   fiscal_inventory_items: custo gerado originalmente (original_cost, preenchido na 1ª correção), quando e quem corrigiu.
-- Os inventários que já existiam ficam FINALIZADO (padrão da coluna), como eram antes.
-- Idempotente: cria as tabelas se faltarem e só acrescenta as colunas que ainda não existem.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS fiscal_inventories (
  id BIGINT NOT NULL AUTO_INCREMENT,
  company_id INT NOT NULL,
  inventory_date DATE NOT NULL,
  stock_filter VARCHAR(20) NOT NULL DEFAULT 'positivos',
  cost_method VARCHAR(20) NOT NULL DEFAULT 'average',
  book_number INT NOT NULL DEFAULT 1,
  initial_page INT NOT NULL DEFAULT 1,
  initial_sheet INT NOT NULL DEFAULT 1,
  final_page INT NULL,
  final_sheet INT NULL,
  page_count INT NOT NULL DEFAULT 0,
  excluded_groups_json LONGTEXT NULL,
  item_count INT NOT NULL DEFAULT 0,
  total_quantity DECIMAL(18,4) NOT NULL DEFAULT 0,
  total_value DECIMAL(18,2) NOT NULL DEFAULT 0,
  warning_message TEXT NULL,
  notes TEXT NULL,
  generated_by_user_id INT NULL,
  generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_fiscal_inventories_company_date (company_id,inventory_date,id),
  KEY idx_fiscal_inventories_company_created (company_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fiscal_inventory_items (
  id BIGINT NOT NULL AUTO_INCREMENT,
  inventory_id BIGINT NOT NULL,
  company_id INT NOT NULL,
  product_id BIGINT NOT NULL,
  product_code VARCHAR(80) NULL,
  product_name VARCHAR(255) NOT NULL,
  product_group VARCHAR(160) NULL,
  unit VARCHAR(20) NULL,
  quantity DECIMAL(18,4) NOT NULL DEFAULT 0,
  last_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
  average_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
  valuation_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
  total_value DECIMAL(18,2) NOT NULL DEFAULT 0,
  stock_source VARCHAR(30) NOT NULL DEFAULT 'ATUAL',
  cost_source VARCHAR(40) NOT NULL DEFAULT 'ATUAL',
  ncm VARCHAR(20) NULL,
  cest VARCHAR(20) NULL,
  cfop VARCHAR(10) NULL,
  icms_cst VARCHAR(10) NULL,
  icms_csosn VARCHAR(10) NULL,
  pis_cst VARCHAR(10) NULL,
  cofins_cst VARCHAR(10) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY ux_fiscal_inventory_item (inventory_id,product_id),
  KEY idx_fiscal_inventory_items_company (company_id,inventory_id),
  KEY idx_fiscal_inventory_items_group (inventory_id,product_group)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventories' AND column_name='name')=0,
  'ALTER TABLE `fiscal_inventories` ADD COLUMN `name` VARCHAR(120) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventories' AND column_name='status')=0,
  'ALTER TABLE `fiscal_inventories` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT ''FINALIZADO''',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventories' AND column_name='generated_by_name')=0,
  'ALTER TABLE `fiscal_inventories` ADD COLUMN `generated_by_name` VARCHAR(160) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventories' AND column_name='generated_origin')=0,
  'ALTER TABLE `fiscal_inventories` ADD COLUMN `generated_origin` VARCHAR(20) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventories' AND column_name='generated_by_accountant_id')=0,
  'ALTER TABLE `fiscal_inventories` ADD COLUMN `generated_by_accountant_id` BIGINT NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventories' AND column_name='finalized_at')=0,
  'ALTER TABLE `fiscal_inventories` ADD COLUMN `finalized_at` DATETIME NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventories' AND column_name='finalized_by_name')=0,
  'ALTER TABLE `fiscal_inventories` ADD COLUMN `finalized_by_name` VARCHAR(160) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventory_items' AND column_name='original_cost')=0,
  'ALTER TABLE `fiscal_inventory_items` ADD COLUMN `original_cost` DECIMAL(18,4) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventory_items' AND column_name='cost_edited_at')=0,
  'ALTER TABLE `fiscal_inventory_items` ADD COLUMN `cost_edited_at` DATETIME NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_inventory_items' AND column_name='cost_edited_by')=0,
  'ALTER TABLE `fiscal_inventory_items` ADD COLUMN `cost_edited_by` VARCHAR(160) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
