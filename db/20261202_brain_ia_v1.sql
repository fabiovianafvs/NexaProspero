-- Nexa Brain com IA (V1): registro de cada pergunta/resposta do assistente com IA.
-- canal: WEB (tela do Brain), WHATSAPP (pergunta pelo WhatsApp), ANALISE (Análise do dia),
--        ALERTA (Explicar com IA), AGENDADO (resumos programados).
-- Serve para o limite diário por usuário/empresa, o consumo na tela e o cache da análise.
CREATE TABLE IF NOT EXISTS brain_ia_mensagens (
  id BIGINT NOT NULL AUTO_INCREMENT,
  company_id INT NOT NULL,
  user_id INT NULL,
  canal VARCHAR(12) NOT NULL DEFAULT 'WEB',
  ref_id BIGINT NULL,
  msg_id VARCHAR(80) NULL,
  telefone VARCHAR(20) NULL,
  pergunta TEXT NULL,
  resposta MEDIUMTEXT NULL,
  ferramentas VARCHAR(255) NULL,
  tokens_in INT NOT NULL DEFAULT 0,
  tokens_out INT NOT NULL DEFAULT 0,
  ok TINYINT(1) NOT NULL DEFAULT 1,
  erro VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_brain_ia_msg (company_id, msg_id),
  KEY idx_brain_ia_company_data (company_id, created_at),
  KEY idx_brain_ia_user_data (company_id, user_id, created_at),
  KEY idx_brain_ia_canal_ref (company_id, canal, ref_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
