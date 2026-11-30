-- Pessoas - Não receber aviso de cobrança no WhatsApp v1: marcação por cliente no cadastro
-- de Pessoas. Quem estiver marcado fica de fora da régua automática de cobrança do WhatsApp
-- (lembretes antes/no dia/depois do vencimento). Envio manual de boleto continua possível.
-- Idempotente: pode ser aplicado mais de uma vez. Não altera dados existentes (padrão 0 = recebe).

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='finance_people')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='finance_people' AND column_name='no_billing_whatsapp')=0,
  'ALTER TABLE `finance_people` ADD COLUMN `no_billing_whatsapp` TINYINT(1) NOT NULL DEFAULT 0',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
