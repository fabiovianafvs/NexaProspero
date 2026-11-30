-- Nexa Próspero · Migração CPlus5 · 11 Lançamentos de estoque (kardex)
-- Cada entrada/saída de estoque do CPlus5, na ordem das datas. O Nexa refaz esses
-- lançamentos ligados às vendas e entradas importadas; o saldo de abertura é calculado
-- para o estoque final ficar igual ao ESTOQUE_ATUAL da planilha de produtos.
SET search_path = dbo, public;
COPY (
  SELECT
    l.id::text                                                      AS "ID_LANCAMENTO_ORIGEM",
    to_char(coalesce(l.dia, m.datadarealizacao, m.data), 'DD/MM/YYYY HH24:MI:SS') AS "DATA",
    pr.codigoprincipal                                              AS "PRODUTO_CODIGO",
    replace(round(l.quantidade, 4)::text, '.', ',')                 AS "QUANTIDADE",
    CASE m.discriminator WHEN 'Venda' THEN 'VENDA' WHEN 'Entrada' THEN 'ENTRADA'
                         WHEN 'Saida' THEN 'SAIDA' WHEN 'EntradaPorAcertoDeEstoque' THEN 'ACERTO'
                         ELSE upper(coalesce(m.discriminator, 'OUTRO')) END AS "TIPO_DOCUMENTO",
    coalesce(m.id::text, '')                                        AS "ID_DOCUMENTO_ORIGEM",
    coalesce(m.numero::text, '')                                    AS "NUMERO_DOCUMENTO",
    coalesce(o.nome, '')                                            AS "OPERACAO",
    coalesce(pe.nome, '')                                           AS "PESSOA_NOME",
    replace(round(coalesce(nullif(i.customediounitario, 0), nullif(i.custofinalunitario, 0),
                  CASE WHEN coalesce(i.quantidade, 0) > 0 THEN i.valortotal / i.quantidade END, 0), 6)::text, '.', ',') AS "CUSTO_UNITARIO"
  FROM lancamentonoestoque l
  JOIN estoque e ON e.id = l.idestoque
  JOIN produtobase pr ON pr.id = e.idproduto
  LEFT JOIN itemdomovimento i ON i.id = l.iditemdomovimento
  LEFT JOIN movimento m ON m.id = i.idmovimento
  LEFT JOIN operacao o ON o.id = m.idoperacao
  LEFT JOIN pessoa pe ON pe.id = m.idparticipante
  WHERE coalesce(pr.codigoprincipal, '') <> '' AND l.quantidade <> 0
  ORDER BY coalesce(l.dia, m.datadarealizacao, m.data), m.numero, l.id
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
