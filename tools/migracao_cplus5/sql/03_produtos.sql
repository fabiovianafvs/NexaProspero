-- Nexa Próspero · Migração CPlus5 · 03 Produtos
-- Mesmas colunas da importação de produtos do Nexa (CODIGO, DESCRICAO, GRUPO, ...),
-- com estoque atual, custo médio e a regra de ICMS do CPlus5 como COD_TRIBUTACAO.
SET search_path = dbo, public;
COPY (
  WITH est AS (
    SELECT idproduto, sum(quantidade) AS qtd, max(quantidademinima) AS minimo
    FROM estoque GROUP BY idproduto
  ), custo AS (
    SELECT DISTINCT ON (idproduto) idproduto, customedio, custoultimacompranaunidadedeestoque AS ultima,
           custodereposicao AS reposicao, custonotafiscalnaunidadedeestoque AS notafiscal
    FROM precodecustodoproduto ORDER BY idproduto, ultimacompra_datadaultimaalteracao DESC NULLS LAST
  ), preco AS (
    SELECT DISTINCT ON (pv.idproduto) pv.idproduto, coalesce(nullif(pv.precooffline_preco, 0), pv.precoonline_preco, 0) AS preco
    FROM precodevendadoproduto pv LEFT JOIN tabeladepreco t ON t.id = pv.idtabeladepreco
    ORDER BY pv.idproduto, (t.codigo IS DISTINCT FROM '000001'), t.codigo
  )
  SELECT
    p.codigoprincipal                                              AS "CODIGO",
    left(trim(p.nome), 255)                                        AS "DESCRICAO",
    coalesce(s.codigo, '')                                         AS "GRUPO",
    coalesce(s.nome, '')                                           AS "DESCRICAO_GRUPO",
    coalesce(un.sigla, 'UN')                                       AS "UNIDADE",
    coalesce(p.codigodebarras, '')                                 AS "CODIGO_BARRA",
    regexp_replace(coalesce(n.codigo, ''), '\D', '', 'g')          AS "NCM",
    regexp_replace(coalesce(ce.codigo, ''), '\D', '', 'g')         AS "CEST",
    coalesce(ci.codigo, 'SEM_REGRA')                               AS "COD_TRIBUTACAO",
    coalesce(ci.nome, 'Sem regra de ICMS no CPlus5')               AS "DESCRICAO_TRIBUTACAO",
    replace(round(coalesce(nullif(c.customedio, 0), nullif(c.ultima, 0), nullif(c.notafiscal, 0), c.reposicao, 0), 4)::text, '.', ',') AS "PRC_CUSTO",
    replace(round(coalesce(pr.preco, 0), 2)::text, '.', ',')       AS "PRC_VENDA",
    coalesce(p.referencia, '')                                     AS "REFERENCIA",
    CASE WHEN p.inativo THEN '0' ELSE '1' END                      AS "ATIVO",
    replace(round(coalesce(e.qtd, 0), 4)::text, '.', ',')          AS "ESTOQUE_ATUAL",
    replace(round(coalesce(e.minimo, 0), 4)::text, '.', ',')       AS "ESTOQUE_MINIMO",
    coalesce(m.nome, '')                                           AS "MARCA",
    CASE WHEN p.discriminator = 'Servico' THEN 'SERVICO' ELSE 'PRODUTO' END AS "TIPO",
    CASE WHEN coalesce(p.controlaestoque, true) THEN 'S' ELSE 'N' END AS "CONTROLA_ESTOQUE"
  FROM produtobase p
  LEFT JOIN secaodeproduto s ON s.id = p.idsecao
  LEFT JOIN unidadedemedida un ON un.id = p.idunidadedeestocagem
  LEFT JOIN ncm n ON n.id = p.idncm
  LEFT JOIN cest ce ON ce.id = p.idcest
  LEFT JOIN classificacaofiscal cf ON cf.id = p.idclassificacaofiscal
  LEFT JOIN calculodeicms ci ON ci.id = cf.idcalculodeicms
  LEFT JOIN est e ON e.idproduto = p.id
  LEFT JOIN custo c ON c.idproduto = p.id
  LEFT JOIN preco pr ON pr.idproduto = p.id
  LEFT JOIN marcadoproduto m ON m.id = p.idmarca
  WHERE coalesce(p.codigoprincipal, '') <> ''
  ORDER BY p.codigoprincipal
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
