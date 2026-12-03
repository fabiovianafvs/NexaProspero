-- Agente de IA "Pedido de compra da obra pelo WhatsApp".
-- O gestor de obra (celular autorizado) escolhe a opção no menu do robô, escolhe o Centro de Custo (a obra) e manda a
-- lista de produtos (texto ou foto). A IA monta a Lista de Compras do Nexa para cotação.
--   compras_listas: centro de custo da lista (cost_center_id) e de onde ela veio (origem WHATSAPP + quem pediu).
--   compras_lista_pendentes: itens que a IA não achou no cadastro de Produtos; o comprador vincula a um produto
--     (vira item normal da lista) ou descarta antes de cotar.
--   ia_obra_pedidos: cada pedido feito pelo WhatsApp (rascunho em conversa → lista criada / cancelado), com o texto e os
--     itens entendidos.
-- Idempotente: cria as tabelas se faltarem e só acrescenta as colunas que ainda não existem.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS compras_listas (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 company_id INT NOT NULL,
 nome VARCHAR(120) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'rascunho',
 created_by INT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 KEY idx_compras_listas_empresa(company_id,status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='compras_listas' AND column_name='cost_center_id')=0,
  'ALTER TABLE `compras_listas` ADD COLUMN `cost_center_id` INT NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='compras_listas' AND column_name='origem')=0,
  'ALTER TABLE `compras_listas` ADD COLUMN `origem` VARCHAR(20) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='compras_listas' AND column_name='origem_info')=0,
  'ALTER TABLE `compras_listas` ADD COLUMN `origem_info` VARCHAR(190) NULL',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

CREATE TABLE IF NOT EXISTS compras_lista_pendentes (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 company_id INT NOT NULL,
 lista_id BIGINT UNSIGNED NOT NULL,
 descricao VARCHAR(255) NOT NULL,
 quantidade DECIMAL(15,3) NOT NULL DEFAULT 1,
 unidade VARCHAR(20) NULL,
 sugestao_produto_id INT NULL,
 status VARCHAR(12) NOT NULL DEFAULT 'PENDENTE',
 produto_id INT NULL,
 resolvido_por INT NULL,
 resolvido_em DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 KEY idx_compras_pend_lista(company_id,lista_id,status),
 CONSTRAINT fk_compras_pend_lista FOREIGN KEY (lista_id) REFERENCES compras_listas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ia_obra_pedidos (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 company_id INT NOT NULL,
 user_id INT NULL,
 telefone VARCHAR(20) NULL,
 chat_id BIGINT NULL,
 cost_center_id INT NULL,
 cost_center_nome VARCHAR(180) NULL,
 status VARCHAR(12) NOT NULL DEFAULT 'RASCUNHO',
 texto MEDIUMTEXT NULL,
 itens_json MEDIUMTEXT NULL,
 lista_id BIGINT UNSIGNED NULL,
 itens_total INT NOT NULL DEFAULT 0,
 itens_pendentes INT NOT NULL DEFAULT 0,
 erro VARCHAR(255) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 KEY idx_ia_obra_empresa(company_id,created_at),
 KEY idx_ia_obra_chat(company_id,chat_id,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
