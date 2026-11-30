-- Nexa Próspero · Migração CPlus5 · 10b XML das entradas de notas
-- Uma linha por nota de entrada com o XML guardado no CPlus5 (não abrir no Excel:
-- a célula do XML passa do limite do Excel; o Nexa lê o arquivo direto).
SET search_path = dbo, public;
COPY (
  SELECT
    m.id::text                                                      AS "ID_ENTRADA_ORIGEM",
    regexp_replace(coalesce(n.chavedeacesso, m.chavedeacesso, ''), '\D', '', 'g') AS "CHAVE_NOTA",
    n.xml                                                           AS "XML"
  FROM movimento m
  JOIN nfe n ON n.id = m.iddocumentofiscal
  WHERE m.discriminator = 'Entrada' AND coalesce(length(n.xml), 0) > 100
  ORDER BY coalesce(m.datadarealizacao, m.data), m.numero
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
