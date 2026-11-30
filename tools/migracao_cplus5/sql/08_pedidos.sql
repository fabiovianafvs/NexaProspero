-- Nexa Próspero · Migração CPlus5 · 08 Pedidos (vendas)
-- Uma linha por item, com os dados da venda repetidos. O estoque das vendas realizadas
-- é refeito pela planilha 11 (lançamentos de estoque), na ordem das datas.
SET search_path = dbo, public;
COPY (
  WITH pag AS (
    SELECT pm.idmovimento, string_agg(DISTINCT mp.nome, ' + ') AS formas
    FROM parceladomovimento pm JOIN meiosdepagamento mp ON mp.id = pm.idmeiodepagamento
    GROUP BY pm.idmovimento
  )
  SELECT
    m.id::text                                                      AS "ID_VENDA_ORIGEM",
    m.numero::text                                                  AS "NUMERO_VENDA",
    to_char(coalesce(m.datadarealizacao, m.data), 'DD/MM/YYYY HH24:MI:SS') AS "DATA",
    CASE m.status WHEN 2 THEN 'FINALIZADO' WHEN 3 THEN 'CANCELADO' ELSE 'ABERTO' END AS "SITUACAO",
    coalesce(p.codigo, '')                                          AS "CLIENTE_CODIGO",
    left(coalesce(p.nome, nullif(m.nomepessoanaocadastrada, ''), 'CONSUMIDOR'), 160) AS "CLIENTE_NOME",
    regexp_replace(coalesce(p.cnpj, p.cpf, m.cnpjcpfpessoanaocadastrada, ''), '\D', '', 'g') AS "CLIENTE_DOCUMENTO",
    coalesce(v.nome, '')                                            AS "VENDEDOR",
    coalesce(o.nome, '')                                            AS "OPERACAO",
    coalesce(pag.formas, '')                                        AS "FORMA_PAGAMENTO",
    replace(round(coalesce(m.valortotaldositens, 0), 2)::text, '.', ',') AS "TOTAL_ITENS",
    replace(round(coalesce(m.desconto_valor, 0), 2)::text, '.', ',')     AS "DESCONTO",
    replace(round(coalesce(m.acrescimo_valor, 0), 2)::text, '.', ',')    AS "ACRESCIMO",
    replace(round(coalesce(m.valordofrete, 0), 2)::text, '.', ',')       AS "FRETE",
    replace(round(coalesce(m.valortotal, 0), 2)::text, '.', ',')         AS "TOTAL",
    coalesce(m.numerodocumentofiscal::text, '')                     AS "NUMERO_NOTA",
    coalesce(m.chavedeacesso, '')                                   AS "CHAVE_NOTA",
    coalesce(m.idordemdeservico::text, '')                          AS "ID_OS_ORIGEM",
    left(coalesce(m.observacaointerna, ''), 2000)                   AS "OBSERVACAO",
    i.numerosequencialdoitem::text                                  AS "ITEM",
    coalesce(pr.codigoprincipal, '')                                AS "PRODUTO_CODIGO",
    left(coalesce(pr.nome, ''), 255)                                AS "PRODUTO_DESCRICAO",
    replace(round(coalesce(i.quantidade, 0), 4)::text, '.', ',')    AS "QUANTIDADE",
    replace(round(coalesce(i.valorunitario, 0), 6)::text, '.', ',') AS "VALOR_UNITARIO",
    replace(round(coalesce(i.desconto_valor, 0) + coalesce(i.valordescontopromocionalrateado, 0), 2)::text, '.', ',') AS "DESCONTO_ITEM",
    replace(round(coalesce(i.valortotal, 0), 2)::text, '.', ',')    AS "TOTAL_ITEM",
    left(coalesce(i.descricaocomplementar, ''), 500)                AS "OBS_ITEM"
  FROM movimento m
  JOIN itemdomovimento i ON i.idmovimento = m.id AND NOT coalesce(i.itemcancelado, false)
  LEFT JOIN produtobase pr ON pr.id = i.idproduto
  LEFT JOIN pessoa p ON p.id = m.idparticipante
  LEFT JOIN pessoa v ON v.id = m.idvendedorprincipal
  LEFT JOIN operacao o ON o.id = m.idoperacao
  LEFT JOIN pag ON pag.idmovimento = m.id
  WHERE m.discriminator = 'Venda'
  ORDER BY coalesce(m.datadarealizacao, m.data), m.numero, i.numerosequencialdoitem
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
