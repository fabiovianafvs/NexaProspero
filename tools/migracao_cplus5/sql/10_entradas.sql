-- Nexa Próspero · Migração CPlus5 · 10 Entradas de notas (compras)
-- Uma linha por item. QUANTIDADE já está na unidade de estoque do CPlus5.
-- O XML de cada nota vem na planilha 10b (entradas_xml), ligada pela chave de acesso.
SET search_path = dbo, public;
COPY (
  SELECT
    m.id::text                                                      AS "ID_ENTRADA_ORIGEM",
    m.numero::text                                                  AS "NUMERO_ENTRADA",
    to_char(coalesce(m.datadarealizacao, m.data), 'DD/MM/YYYY HH24:MI:SS') AS "DATA_ENTRADA",
    coalesce(to_char(coalesce(m.datadeemissaodocumentofiscal, m.datafiscal), 'DD/MM/YYYY'), '') AS "DATA_EMISSAO",
    CASE m.status WHEN 2 THEN 'REALIZADA' WHEN 3 THEN 'CANCELADA' ELSE 'ABERTA' END AS "SITUACAO",
    coalesce(p.codigo, '')                                          AS "FORNECEDOR_CODIGO",
    left(coalesce(p.nome, ''), 160)                                 AS "FORNECEDOR_NOME",
    regexp_replace(coalesce(p.cnpj, p.cpf, ''), '\D', '', 'g')      AS "FORNECEDOR_DOCUMENTO",
    coalesce(m.numerodocumentofiscal::text, '')                     AS "NUMERO_NOTA",
    coalesce(m.seriedocumentofiscal::text, '')                      AS "SERIE",
    coalesce(m.modelo::text, '')                                    AS "MODELO",
    regexp_replace(coalesce(m.chavedeacesso, ''), '\D', '', 'g')    AS "CHAVE_NOTA",
    coalesce(o.nome, '')                                            AS "OPERACAO",
    replace(round(coalesce(m.valortotal, 0), 2)::text, '.', ',')    AS "TOTAL_NOTA",
    i.numerosequencialdoitem::text                                  AS "ITEM",
    coalesce(i.codigodoprodutonofornecedor, '')                     AS "CODIGO_NO_FORNECEDOR",
    coalesce(pr.codigoprincipal, '')                                AS "PRODUTO_CODIGO",
    left(coalesce(pr.nome, ''), 255)                                AS "PRODUTO_DESCRICAO",
    replace(round(coalesce(i.quantidade, 0) * coalesce(nullif(i.fatordeconversao_valor, 0), 1), 4)::text, '.', ',') AS "QUANTIDADE",
    replace(round(CASE WHEN coalesce(i.quantidade, 0) * coalesce(nullif(i.fatordeconversao_valor, 0), 1) > 0
                       THEN coalesce(i.valortotal, 0) / (i.quantidade * coalesce(nullif(i.fatordeconversao_valor, 0), 1)) ELSE 0 END, 6)::text, '.', ',') AS "CUSTO_UNITARIO",
    replace(round(coalesce(i.valortotal, 0), 2)::text, '.', ',')    AS "TOTAL_ITEM"
  FROM movimento m
  JOIN itemdomovimento i ON i.idmovimento = m.id AND NOT coalesce(i.itemcancelado, false)
  LEFT JOIN produtobase pr ON pr.id = i.idproduto
  LEFT JOIN pessoa p ON p.id = m.idparticipante
  LEFT JOIN operacao o ON o.id = m.idoperacao
  WHERE m.discriminator = 'Entrada'
  ORDER BY coalesce(m.datadarealizacao, m.data), m.numero, i.numerosequencialdoitem
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
