-- NF-e das Saídas fiscais (devolução a fornecedor e demais saídas manuais): transporte e volumes.
--   fiscal_documents.transport_json = {"mod":"0".."4"|"9","vol":{"qvol","esp","marca","nvol","peso_l","peso_b"}}
--   A transportadora fica em fiscal_document_participants (role TRANSPORTADOR), como no Pedido Detalhado.
-- Idempotente: só cria a coluna se faltar. Sem esta migração o XML continua com modFrete 9.
SET NAMES utf8mb4;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='fiscal_documents' AND column_name='transport_json')=0,
  'ALTER TABLE `fiscal_documents` ADD COLUMN `transport_json` TEXT NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
