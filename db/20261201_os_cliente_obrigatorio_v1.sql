-- O.S. - opção "Habilita cliente obrigatório" (Configurações da O.S.).
-- Marcada: a O.S. (Desktop e Mobile) só é salva com um cliente selecionado.
-- Desmarcada (padrão): pode lançar O.S. sem cliente, como hoje.
-- Idempotente: só cria a coluna se ainda não existir.
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='os_settings')=1
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='os_settings' AND column_name='require_customer')=0,
  'ALTER TABLE `os_settings` ADD COLUMN `require_customer` TINYINT(1) NOT NULL DEFAULT 0',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
