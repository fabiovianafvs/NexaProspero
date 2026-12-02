-- Central do Contador — Produtos (cadastro com a tributação) v1.
-- Importação da tributação ajustada pelo contador: um registro por arquivo enviado (andamento dos lotes)
-- e o histórico de cada campo alterado (valor anterior e novo), só com INSERT.
-- A tela Produtos e a exportação funcionam sem esta atualização; só a importação depende dela.

CREATE TABLE IF NOT EXISTS accounting_tax_import_jobs (
  id BIGINT NOT NULL AUTO_INCREMENT,
  company_id INT NOT NULL,
  accountant_id BIGINT NOT NULL,
  token CHAR(48) NOT NULL,
  original_name VARCHAR(255) NOT NULL DEFAULT '',
  stored_path VARCHAR(500) NOT NULL DEFAULT '',
  clear_empty TINYINT(1) NOT NULL DEFAULT 0,
  columns_json TEXT NULL,
  summary_json MEDIUMTEXT NULL,
  rows_total INT NOT NULL DEFAULT 0,
  rows_done INT NOT NULL DEFAULT 0,
  rows_changed INT NOT NULL DEFAULT 0,
  rows_unchanged INT NOT NULL DEFAULT 0,
  rows_skipped INT NOT NULL DEFAULT 0,
  fields_changed INT NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL DEFAULT 'CONFERIDO',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ux_accounting_tax_import_token (token),
  KEY idx_accounting_tax_import_company (company_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS accounting_tax_import_changes (
  id BIGINT NOT NULL AUTO_INCREMENT,
  company_id INT NOT NULL,
  job_id BIGINT NOT NULL,
  accountant_id BIGINT NOT NULL,
  product_id BIGINT NOT NULL,
  field_name VARCHAR(40) NOT NULL,
  old_value VARCHAR(120) NULL,
  new_value VARCHAR(120) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_accounting_tax_changes_job (job_id),
  KEY idx_accounting_tax_changes_product (company_id, product_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
