-- Migração CPlus5 v1: estrutura do migrador CPlus5 -> Nexa (Central de Importações).
-- migr_cplus5_jobs  = pacote de planilhas enviado pela empresa, vínculos e andamento das etapas.
-- migr_source_map   = de/para registro do CPlus5 -> registro do Nexa (não duplica ao repetir).
-- migr_extrato      = extrato das contas do CPlus5, só para consulta (não mexe no saldo).
-- Idempotente: pode ser aplicado mais de uma vez. Não altera dados existentes.

CREATE TABLE IF NOT EXISTS migr_cplus5_jobs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT NOT NULL,
  token CHAR(32) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'ATIVO',
  files_json MEDIUMTEXT NULL,
  config_json MEDIUMTEXT NULL,
  steps_json MEDIUMTEXT NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_migr_cplus5_token (token),
  KEY idx_migr_cplus5_company (company_id, status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS migr_source_map (
  company_id INT NOT NULL,
  source_system VARCHAR(20) NOT NULL,
  entity VARCHAR(30) NOT NULL,
  source_id VARCHAR(64) NOT NULL,
  target_id BIGINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (company_id, source_system, entity, source_id),
  KEY idx_migr_source_target (company_id, source_system, entity, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS migr_extrato (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT NOT NULL,
  source_system VARCHAR(20) NOT NULL,
  source_id VARCHAR(64) NOT NULL,
  bank_account_id INT NULL,
  conta_codigo VARCHAR(30) NULL,
  conta_nome VARCHAR(120) NULL,
  data DATE NULL,
  tipo VARCHAR(10) NULL,
  valor DECIMAL(15,2) NOT NULL DEFAULT 0,
  historico VARCHAR(255) NULL,
  documento VARCHAR(60) NULL,
  pessoa VARCHAR(160) NULL,
  natureza VARCHAR(160) NULL,
  situacao VARCHAR(15) NULL,
  observacao TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_migr_extrato_source (company_id, source_system, source_id),
  KEY idx_migr_extrato_conta (company_id, bank_account_id, data)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
