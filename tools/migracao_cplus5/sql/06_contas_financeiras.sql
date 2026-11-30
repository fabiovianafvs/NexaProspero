-- Nexa Próspero · Migração CPlus5 · 06 Contas financeiras (caixas e bancos)
-- Cada conta com o saldo de hoje no CPlus5 (soma dos lançamentos não cancelados).
-- No Nexa esse saldo entra como SALDO INICIAL da conta.
SET search_path = dbo, public;
COPY (
  SELECT
    c.codigo                                                        AS "CONTA_CODIGO",
    left(c.nome, 120)                                               AS "CONTA_NOME",
    CASE WHEN c.discriminator = 'ContaBancaria' THEN 'BANCO' ELSE 'CAIXA' END AS "TIPO",
    coalesce(b.nome, '')                                            AS "BANCO",
    coalesce(b.codigo, '')                                          AS "BANCO_CODIGO",
    trim(coalesce(c.numerodaagencia, '') || CASE WHEN coalesce(c.numerodaagenciadv, '') <> '' THEN '-' || c.numerodaagenciadv ELSE '' END) AS "AGENCIA",
    trim(coalesce(c.numerodaconta, '') || CASE WHEN coalesce(c.numerodacontadv, '') <> '' THEN '-' || c.numerodacontadv ELSE '' END) AS "NUMERO_CONTA",
    CASE WHEN c.ativa THEN '1' ELSE '0' END                         AS "ATIVO",
    replace(round(coalesce((SELECT sum(m.valor) FROM movimentodeconta m
                             WHERE m.idconta = c.id AND m.idusuarioqueefetuoucancelamento IS NULL), 0), 2)::text, '.', ',') AS "SALDO_ATUAL",
    to_char(now(), 'DD/MM/YYYY')                                    AS "DATA_SALDO"
  FROM conta c
  LEFT JOIN banco b ON b.id = c.idbanco
  WHERE c.discriminator IN ('ContaBancaria', 'ContaCaixa')
  ORDER BY c.codigo
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
