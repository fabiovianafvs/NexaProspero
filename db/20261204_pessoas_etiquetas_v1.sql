-- Pessoas - Etiquetas v1: etiquetas livres no cadastro de Pessoas (aba Etiquetas), usadas
-- também para escolher o público das Campanhas do WhatsApp ("Por etiquetas": enviar para quem
-- tem e não enviar para quem tem). Uma linha por pessoa + etiqueta; tag_key = etiqueta em
-- minúsculas (não repete na mesma pessoa e é por ela que se pesquisa).
-- Idempotente: pode ser aplicado mais de uma vez. Não altera dados existentes.

CREATE TABLE IF NOT EXISTS `finance_people_tags` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT NOT NULL,
  `person_id` INT NOT NULL,
  `tag` VARCHAR(30) NOT NULL,
  `tag_key` VARCHAR(30) NOT NULL,
  `created_by` INT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_fpt_person_tag` (`company_id`, `person_id`, `tag_key`),
  KEY `idx_fpt_company_tag` (`company_id`, `tag_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
