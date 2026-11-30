-- Pessoas - ISS retido pelo tomador v1: regra por cliente para a NFS-e.
-- '' = conforme a tributação do produto (padrão, nada muda); 'RETER' = sempre reter; 'NAO_RETER' = nunca reter.
-- Idempotente: pode ser aplicado mais de uma vez. Não altera dados existentes.

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='finance_people')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='finance_people' AND column_name='nfse_iss_withheld')=0,
  'ALTER TABLE `finance_people` ADD COLUMN `nfse_iss_withheld` VARCHAR(12) NOT NULL DEFAULT \'\'',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
