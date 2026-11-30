-- Nexa Próspero · Migração CPlus5 · 07 Movimento financeiro (extrato das contas)
-- Extrato completo, só para consulta no Nexa (o saldo vem da planilha 06).
SET search_path = dbo, public;
COPY (
  SELECT
    m.id::text                                                      AS "ID_MOVIMENTO_ORIGEM",
    coalesce(m.codigo::text, '')                                    AS "CODIGO",
    c.codigo                                                        AS "CONTA_CODIGO",
    c.nome                                                          AS "CONTA_NOME",
    to_char(m.datadomovimento, 'DD/MM/YYYY')                        AS "DATA",
    CASE WHEN m.valor < 0 THEN 'DEBITO' ELSE 'CREDITO' END          AS "TIPO",
    replace(round(m.valor, 2)::text, '.', ',')                      AS "VALOR",
    coalesce(m.historico, '')                                       AS "HISTORICO",
    coalesce(m.numerododocumento, '')                               AS "NUMERO_DO_DOCUMENTO",
    coalesce(p.codigo, '')                                          AS "PESSOA_CODIGO",
    coalesce(p.nome, '')                                            AS "PESSOA_NOME",
    coalesce(nl.codigo, '')                                         AS "NATUREZA_CODIGO",
    coalesce(nl.nome, '')                                           AS "NATUREZA_NOME",
    CASE WHEN m.idusuarioqueefetuoucancelamento IS NULL THEN 'ATIVO' ELSE 'CANCELADO' END AS "SITUACAO",
    coalesce(m.observacao, '')                                      AS "OBSERVACAO"
  FROM movimentodeconta m
  JOIN conta c ON c.id = m.idconta
  LEFT JOIN pessoa p ON p.id = m.idpessoa
  LEFT JOIN naturezadelancamento nl ON nl.id = m.idnaturezalancamento
  ORDER BY m.datadomovimento, m.codigo
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
