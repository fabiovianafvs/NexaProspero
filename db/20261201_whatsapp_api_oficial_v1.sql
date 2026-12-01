-- WhatsApp - API Oficial (Meta / WhatsApp Cloud API) v1.
-- Cada empresa escolhe como o WhatsApp dela funciona: QR Code (motor próprio, como hoje) ou
-- API Oficial da Meta (número cadastrado no WhatsApp Business Platform, sem QR Code).
-- Idempotente: pode ser aplicado mais de uma vez. Não altera dados existentes.
--
-- whatsapp_oficial:         dados da Meta por empresa (token e "app secret" criptografados),
--                           modelos aprovados (cópia da Meta) e modelos usados fora da janela de 24 h.
-- whatsapp_oficial_janela:  última mensagem recebida de cada número (janela de 24 h da Meta:
--                           depois dela só é possível enviar modelo aprovado).
-- whatsapp_outbox.template_json e whatsapp_campaign_recipients.template_json:
--                           modelo aprovado (nome, idioma e variáveis já preenchidas) de campanhas e
--                           cobranças enviadas pela API Oficial.

CREATE TABLE IF NOT EXISTS whatsapp_oficial (
  company_id INT NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 0,
  phone_number_id VARCHAR(40) NOT NULL DEFAULT '',
  waba_id VARCHAR(40) NOT NULL DEFAULT '',
  token_enc TEXT NULL,
  app_secret_enc TEXT NULL,
  verify_token VARCHAR(80) NOT NULL DEFAULT '',
  api_version VARCHAR(10) NOT NULL DEFAULT 'v25.0',
  display_phone VARCHAR(40) NULL,
  verified_name VARCHAR(150) NULL,
  quality VARCHAR(20) NULL,
  fallback_json TEXT NULL,
  templates_json MEDIUMTEXT NULL,
  templates_at DATETIME NULL,
  last_webhook_at DATETIME NULL,
  updated_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (company_id),
  KEY idx_wa_of_pnid (phone_number_id),
  KEY idx_wa_of_verify (verify_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS whatsapp_oficial_janela (
  company_id INT NOT NULL,
  phone VARCHAR(20) NOT NULL,
  last_in_at DATETIME NOT NULL,
  PRIMARY KEY (company_id, phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='whatsapp_outbox')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='whatsapp_outbox' AND column_name='template_json')=0,
  'ALTER TABLE `whatsapp_outbox` ADD COLUMN `template_json` TEXT NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='whatsapp_campaign_recipients')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='whatsapp_campaign_recipients' AND column_name='template_json')=0,
  'ALTER TABLE `whatsapp_campaign_recipients` ADD COLUMN `template_json` TEXT NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
