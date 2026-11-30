-- Nexa Próspero · Migração CPlus5 · 09 Ordens de serviço
-- Uma linha por produto/serviço da O.S. (O.S. sem itens vem numa linha só).
-- A O.S. não mexe no estoque: no CPlus5 quem baixa é a venda gerada por ela.
SET search_path = dbo, public;
COPY (
  SELECT
    o.id::text                                                      AS "ID_OS_ORIGEM",
    o.codigo::text                                                  AS "NUMERO_OS",
    to_char(o.datadaentrada, 'DD/MM/YYYY HH24:MI:SS')               AS "DATA_ENTRADA",
    coalesce(to_char(o.dataagendada, 'DD/MM/YYYY HH24:MI:SS'), '')  AS "DATA_PREVISTA",
    coalesce(to_char(coalesce(o.datadabaixa, o.datadasolucao, o.datadocancelamento), 'DD/MM/YYYY HH24:MI:SS'), '') AS "DATA_ENCERRAMENTO",
    CASE o.situacaodaordemdeservico WHEN 1 THEN 'ABERTA' WHEN 4 THEN 'CANCELADA' WHEN 3 THEN 'FATURADA' ELSE 'FINALIZADA' END AS "SITUACAO",
    coalesce(st.nome, '')                                           AS "STATUS_CPLUS5",
    coalesce(p.codigo, '')                                          AS "CLIENTE_CODIGO",
    left(coalesce(p.nome, nullif(o.nomeclientenaocadastrado, ''), 'CLIENTE NÃO IDENTIFICADO'), 180) AS "CLIENTE_NOME",
    regexp_replace(coalesce(p.cnpj, p.cpf, o.cnpjcpfclientenaocadastrado, ''), '\D', '', 'g') AS "CLIENTE_DOCUMENTO",
    coalesce(nullif(o.telefonedecontato, ''), p.telefoneprincipal, '') AS "TELEFONE",
    coalesce(o.pessoadecontato, '')                                 AS "CONTATO",
    left(coalesce(eq.nome, o.nomeequipamentonaocadastrado, ''), 180) AS "EQUIPAMENTO",
    coalesce(o.identificadordoequipamento, '')                      AS "IDENTIFICACAO_EQUIPAMENTO",
    coalesce(o.descricaodaocorrencia, '')                           AS "PROBLEMA",
    coalesce(o.descricaodoservico, '')                              AS "SERVICO_EXECUTADO",
    coalesce(o.observacaodoequipamento, '')                         AS "OBSERVACAO",
    coalesce(tec.nome, '')                                          AS "TECNICO",
    replace(round(coalesce(o.desconto_valor, 0), 2)::text, '.', ',') AS "DESCONTO",
    replace(round(coalesce(o.acrescimo_valor, 0), 2)::text, '.', ',') AS "ACRESCIMO",
    replace(round(coalesce(o.valortotal, 0), 2)::text, '.', ',')    AS "TOTAL",
    coalesce((SELECT m.id::text FROM movimento m WHERE m.idordemdeservico = o.id AND m.discriminator = 'Venda' AND m.status <> 3
              ORDER BY m.datadarealizacao DESC NULLS LAST LIMIT 1), '') AS "ID_VENDA_ORIGEM",
    coalesce(pr.codigoprincipal, '')                                AS "PRODUTO_CODIGO",
    left(coalesce(pr.nome, ''), 180)                                AS "PRODUTO_DESCRICAO",
    CASE WHEN pr.discriminator = 'Servico' THEN 'SERVICO' WHEN pr.id IS NULL THEN '' ELSE 'PRODUTO' END AS "TIPO_ITEM",
    coalesce(un.sigla, '')                                          AS "UNIDADE",
    replace(round(coalesce(it.quantidade, 0), 4)::text, '.', ',')   AS "QUANTIDADE",
    replace(round(coalesce(it.valorunitario, 0), 4)::text, '.', ',') AS "VALOR_UNITARIO",
    replace(round(coalesce(it.valortotal, 0), 2)::text, '.', ',')   AS "TOTAL_ITEM",
    left(coalesce(it.informacoescomplementares, ''), 255)           AS "OBS_ITEM"
  FROM ordemdeservicobase o
  LEFT JOIN statusdaassistencia st ON st.id = o.idstatusdaassistencia
  LEFT JOIN pessoa p ON p.id = o.idcliente
  LEFT JOIN pessoa tec ON tec.id = o.idtecnicoresponsavel
  LEFT JOIN equipamento eq ON eq.id = o.idequipamento
  LEFT JOIN produtodaordemdeservico it ON it.idordemdeservico = o.id AND NOT coalesce(it.cancelado, false)
  LEFT JOIN produtobase pr ON pr.id = it.idproduto
  LEFT JOIN unidadedemedida un ON un.id = pr.idunidadedeestocagem
  ORDER BY o.codigo, it.id
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
