-- Link de consulta de parcelas v1 (Contas a Receber): o cliente da empresa digita CPF/CNPJ + data de
-- nascimento/abertura, vê as parcelas em aberto, marca as que quer pagar e paga com Pix na tela.
-- Quando o banco confirma o Pix, o Nexa dá baixa sozinho nas parcelas (config em app_config chave portal_parcelas).
-- Idempotente: pode ser aplicado mais de uma vez.

-- Tentativas de consulta (limite contra adivinhação). Guarda só o hash do documento, nunca o CPF/CNPJ.
CREATE TABLE IF NOT EXISTS portal_parcelas_tentativas (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT NOT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  doc_hash CHAR(64) NOT NULL DEFAULT '',
  ok TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ppt_ip (company_id, ip, created_at),
  KEY idx_ppt_doc (company_id, doc_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada Pix gerado pelo link. status: AGUARDANDO / BAIXADO (pago e parcelas baixadas) / CONFERIR (pago, mas a baixa
-- precisa de conferência) / EXPIRADO / ERRO. Nunca é apagado.
CREATE TABLE IF NOT EXISTS portal_parcelas_pix (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT NOT NULL,
  person_id INT NOT NULL,
  person_name VARCHAR(160) NULL,
  payment_method_id INT NOT NULL,
  bank_account_id INT NULL,
  provider VARCHAR(30) NOT NULL,
  txid VARCHAR(40) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'AGUARDANDO',
  provider_status VARCHAR(40) NULL,
  amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  pix_copy_paste TEXT NULL,
  qr_image LONGTEXT NULL,
  expires_at DATETIME NULL,
  e2eid VARCHAR(100) NULL,
  paid_at DATETIME NULL,
  paid_amount DECIMAL(15,2) NULL,
  settled_at DATETIME NULL,
  message VARCHAR(500) NULL,
  session_key CHAR(64) NULL,
  request_payload LONGTEXT NULL,
  response_payload LONGTEXT NULL,
  last_check_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_ppp_txid (company_id, txid),
  KEY idx_ppp_status (company_id, status, created_at),
  KEY idx_ppp_person (company_id, person_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Parcelas de cada Pix, com o valor calculado na hora de gerar (principal + multa + juros − desconto).
CREATE TABLE IF NOT EXISTS portal_parcelas_pix_itens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT NOT NULL,
  pix_id BIGINT UNSIGNED NOT NULL,
  receivable_id INT NOT NULL,
  due_date DATE NULL,
  principal_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  fine_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  interest_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  discount_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  total_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  settlement_id INT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_pppi (pix_id, receivable_id),
  KEY idx_pppi_receivable (company_id, receivable_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
