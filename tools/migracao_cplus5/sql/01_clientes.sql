-- Nexa Próspero · Migração CPlus5 · 01 Clientes
-- Clientes do CPlus5 e também as pessoas que aparecem como cliente em títulos a receber,
-- vendas e ordens de serviço (para nenhum lançamento ficar sem dono).
SET search_path = dbo, public;
COPY (
  WITH alvo AS (
    SELECT id FROM cliente
    UNION SELECT idpessoa FROM tituloareceber WHERE idpessoa IS NOT NULL
    UNION SELECT idparticipante FROM movimento WHERE discriminator = 'Venda' AND idparticipante IS NOT NULL
    UNION SELECT idcliente FROM ordemdeservicobase WHERE idcliente IS NOT NULL
  )
  SELECT
    p.codigo                                                        AS "CODIGO",
    p.codigo                                                        AS "CODIGO_INTEGRACAO",
    left(trim(p.nome), 160)                                         AS "NOME",
    left(trim(coalesce(p.nomefantasia, '')), 160)                   AS "NOME_FANTASIA",
    regexp_replace(coalesce(nullif(p.cnpj, ''), nullif(p.cpf, ''), ''), '\D', '', 'g') AS "CNPJ_CPF",
    CASE WHEN p.discriminator = 'PessoaJuridica' THEN 'J' ELSE 'F' END AS "TIPO_PESSOA",
    coalesce(p.rg, '')                                              AS "RG",
    coalesce(p.inscricaoestadual, '')                               AS "INSCRICAO_ESTADUAL",
    coalesce(p.inscricaomunicipal, '')                              AS "INSCRICAO_MUNICIPAL",
    coalesce(to_char(coalesce(p.datadenascimento, p.datadafundacao), 'DD/MM/YYYY'), '') AS "DATA_NASCIMENTO",
    coalesce(p.emailprincipal, '')                                  AS "EMAIL",
    regexp_replace(coalesce(p.telefoneprincipal, ''), '\D', '', 'g') AS "TELEFONE",
    regexp_replace(coalesce(nullif(p.celularprincipal, ''), ''), '\D', '', 'g') AS "CELULAR",
    regexp_replace(coalesce(p.cep, ''), '\D', '', 'g')              AS "CEP",
    coalesce(p.logradouro, '')                                      AS "ENDERECO",
    coalesce(p.numerologradouro, '')                                AS "NUMERO",
    coalesce(p.complemento, '')                                     AS "COMPLEMENTO",
    coalesce(p.bairro, '')                                          AS "BAIRRO",
    coalesce(nullif(p.nomemunicipio, ''), mu.nomemunicipio, '')     AS "MUNICIPIO",
    coalesce(mu.codigoibge::text, '')                               AS "CODIGO_IBGE",
    coalesce(uf.sigla, '')                                          AS "UF",
    coalesce(to_char(coalesce(cl.datadecadastro, p.datadaultimaalteracao), 'DD/MM/YYYY'), '') AS "DATA_CADASTRO",
    coalesce(p.observacao, '')                                      AS "OBSERVACAO",
    CASE WHEN coalesce((to_jsonb(cl)->>'inativa')::boolean, (to_jsonb(p)->>'inativa')::boolean, false) THEN '0' ELSE '1' END AS "ATIVO",
    replace(round(coalesce(cl.limitecredito, 0), 2)::text, '.', ',') AS "LIMITE_CREDITO",
    CASE WHEN cl.id IS NOT NULL THEN 'S' ELSE 'N' END               AS "CLIENTE_CADASTRADO"
  FROM alvo a
  JOIN pessoa p ON p.id = a.id
  LEFT JOIN cliente cl ON cl.id = p.id
  LEFT JOIN municipio mu ON mu.id = p.idmunicipio
  LEFT JOIN ufestado uf ON uf.id = p.iduf
  ORDER BY p.codigo
) TO STDOUT WITH (FORMAT csv, HEADER, DELIMITER ';', ENCODING 'UTF8');
