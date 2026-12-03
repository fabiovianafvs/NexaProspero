-- Pedido - status "Incompleto" v1: permite gravar o status "incompleto" nos pedidos
-- (pedido em andamento do Pedido PDV com Retirada/Entrega, antes do "Aberto").
-- Se a coluna pedidos.status for ENUM (bases antigas), troca por VARCHAR(30) mantendo
-- os valores atuais, se aceita nulo e o padrão "aberto". Se já for texto, não faz nada.
-- Idempotente: pode ser aplicado mais de uma vez.

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='pedidos' AND column_name='status'
      AND (data_type='enum' OR (data_type IN ('varchar','char') AND character_maximum_length < 10)))=1,
  CONCAT('ALTER TABLE `pedidos` MODIFY `status` VARCHAR(30) ',
    (SELECT IF(is_nullable='YES','NULL','NOT NULL') FROM information_schema.columns
      WHERE table_schema=DATABASE() AND table_name='pedidos' AND column_name='status' LIMIT 1),
    ' DEFAULT ''aberto'''),
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
