-- NFS-e Nacional - alíquotas do mês na Tributação de serviço (Configurações fiscais > Tributações).
-- A contabilidade manda todo mês: alíquota sem retenção (= iss_rate, já existente),
-- alíquota com retenção (iss_rate_withheld) e alíquota do Simples Nacional (sn_total_tax_rate,
-- vai no pTotTribSN). Com nfse_rates_live = 1, a emissão da NFS-e Nacional lê as alíquotas
-- direto da tributação, sem precisar copiar para os serviços (Utilitários).
-- Idempotente: só cria as colunas que ainda não existem.
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_tax_profiles' AND column_name='nfse_rates_live')=0,
  'ALTER TABLE `fiscal_tax_profiles` ADD COLUMN `nfse_rates_live` TINYINT(1) NOT NULL DEFAULT 0',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_tax_profiles' AND column_name='iss_rate_withheld')=0,
  'ALTER TABLE `fiscal_tax_profiles` ADD COLUMN `iss_rate_withheld` DECIMAL(12,4) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_tax_profiles' AND column_name='sn_total_tax_rate')=0,
  'ALTER TABLE `fiscal_tax_profiles` ADD COLUMN `sn_total_tax_rate` DECIMAL(7,2) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_tax_profiles' AND column_name='nfse_rates_updated_at')=0,
  'ALTER TABLE `fiscal_tax_profiles` ADD COLUMN `nfse_rates_updated_at` DATETIME NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
