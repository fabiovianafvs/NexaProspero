-- Nexa Próspero · Migração CPlus5 · 04 Contas a Receber
-- Todos os títulos (abertos, quitados e cancelados). Quitados entram no Nexa como já
-- pagos, só para consulta: a baixa NÃO lança de novo no saldo da conta.
SET search_path = dbo, public;
COPY (
  WITH baixa AS (
    SELECT DISTINCT ON (b.idtituloareceber) b.idtituloareceber,
           coalesce(b.datarazao, b.datadomovimentonobanco) AS data_baixa, c.codigo AS conta_codigo, c.nome AS conta_nome
    FROM baixadetituloareceber b LEFT JOIN conta c ON c.id = b.idconta
    WHERE NOT coalesce(b.cancelada, false) AND NOT coalesce(b.estornada, false)
    ORDER BY b.idtituloareceber, coalesce(b.datarazao, b.datadomovimentonobanco) DESC NULLS LAST
  ), origem AS (
    SELECT pm.id AS idparcela, pm.idmovimento FROM parceladomovimento pm
  )
  SELECT
    t.id::text                                                     AS "ID_TITULO_ORIGEM",
    t.codigo::text                                                 AS "CODIGO_TITULO",
    coalesce(p.codigo, '')                                         AS "PESSOA_CODIGO",
    left(coalesce(p.nome, 'CLIENTE NÃO IDENTIFICADO'), 160)        AS "PESSOA_NOME",
    coalesce(t.numerododocumento, '')                              AS "NUMERO_DO_DOCUMENTO",
    coalesce(t.parcela, '')                                        AS "PARCELA",
    coalesce(t.historico, '')                                      AS "HISTORICO",
    coalesce(to_char(t.datadeemissao, 'DD/MM/YYYY'), '')           AS "DATA_EMISSAO",
    coalesce(to_char(t.datadevencimento, 'DD/MM/YYYY'), '')        AS "DATA_VENCIMENTO",
    coalesce(to_char(t.datadevencimentooriginal, 'DD/MM/YYYY'), '') AS "VENCIMENTO_ORIGINAL",
    replace(round(coalesce(t.valor, 0), 2)::text, '.', ',')        AS "VALOR",
    replace(round(CASE WHEN t.status = 3 THEN 0 ELSE coalesce(t.valoremaberto, 0) END, 2)::text, '.', ',') AS "VALOR_EM_ABERTO",
    replace(round(coalesce(t.valortotalbaixadosemacrescimoedesconto, 0), 2)::text, '.', ',') AS "VALOR_BAIXADO",
    replace(round(coalesce(t.valortotaljurosbaixada, 0), 2)::text, '.', ',')  AS "JUROS_BAIXADO",
    replace(round(coalesce(t.valortotalmultabaixada, 0), 2)::text, '.', ',')  AS "MULTA_BAIXADA",
    replace(round(coalesce(t.valortotaldescontobaixado, 0) + coalesce(t.valortotaldescontocreditoabatimento, 0) + coalesce(t.valortotalabatimentocreditoabatimento, 0), 2)::text, '.', ',') AS "DESCONTO_BAIXADO",
    coalesce(to_char(coalesce(t.datadabaixatotal, b.data_baixa), 'DD/MM/YYYY'), '') AS "DATA_BAIXA",
    coalesce(b.conta_codigo, '')                                   AS "CONTA_BAIXA_CODIGO",
    coalesce(b.conta_nome, '')                                     AS "CONTA_BAIXA_NOME",
    CASE WHEN t.status = 3 THEN 'CANCELADO'
         WHEN t.status = 1 OR coalesce(t.valoremaberto, 0) <= 0 THEN 'PAGO'
         WHEN coalesce(t.valortotalbaixadosemacrescimoedesconto, 0) > 0 THEN 'PARCIAL'
         ELSE 'ABERTO' END                                         AS "SITUACAO",
    coalesce(nl.codigo, '')                                        AS "NATUREZA_CODIGO",
    coalesce(nl.nome, '')                                          AS "NATUREZA_NOME",
    coalesce(mp.nome, '')                                          AS "MEIO_PAGAMENTO",
    coalesce(cc.nome, '')                                          AS "CENTRO_CUSTO",
    coalesce(o.idmovimento::text, '')                              AS "ID_VENDA_ORIGEM",
    coalesce(t.observacao, '')                                     AS "OBSERVACAO",
    coalesce(t.motivocancelamento, '')                             AS "MOTIVO_CANCELAMENTO"
  FROM tituloareceber t
  LEFT JOIN pessoa p ON p.id = t.idpessoa
  LEFT JOIN baixa b ON b.idtituloareceber = t.id
  LEFT JOIN origem o ON o.idparcela = t.idparceladeorigem
  LEFT JOIN naturezadelancamento nl ON nl.id = t.idnaturezadelancamento
  LEFT JOIN meiosdepagamento mp ON mp.id = t.idmeiodepagamento
  LEFT JOIN centrodecusto cc ON cc.id = t.idcentrodecusto
  ORDER BY t.datadevencimento, t.codigo
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
