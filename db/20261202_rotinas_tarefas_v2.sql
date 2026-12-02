-- Rotinas e Tarefas V2 (módulo do SaaS rotinas_tarefas): rotinas = checklists que se repetem
-- (dias da semana ou uma vez por mês) e geram tarefas sozinhas; checklist dentro da tarefa.
-- Idempotente: cria tabelas novas e só acrescenta a coluna/índice em rt_tarefas se ainda não existirem.

CREATE TABLE IF NOT EXISTS rt_rotinas (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT UNSIGNED NOT NULL,
  titulo VARCHAR(160) NOT NULL,
  descricao TEXT NULL,
  responsavel_id INT UNSIGNED NULL,
  setor_id INT UNSIGNED NULL,
  prioridade VARCHAR(10) NOT NULL DEFAULT 'NORMAL',
  frequencia VARCHAR(10) NOT NULL DEFAULT 'SEMANA',
  dias_semana VARCHAR(20) NULL,
  dia_mes TINYINT UNSIGNED NULL,
  hora_limite TIME NULL,
  exige_foto TINYINT(1) NOT NULL DEFAULT 0,
  data_inicio DATE NOT NULL,
  data_fim DATE NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  gerada_ate DATE NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_rt_rotinas_company (company_id, ativo, gerada_ate)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rt_rotina_itens (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT UNSIGNED NOT NULL,
  rotina_id INT UNSIGNED NOT NULL,
  ordem SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  texto VARCHAR(200) NOT NULL,
  exige_foto TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_rt_rotina_itens (company_id, rotina_id, ordem)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rt_tarefa_itens (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT UNSIGNED NOT NULL,
  tarefa_id INT UNSIGNED NOT NULL,
  ordem SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  texto VARCHAR(200) NOT NULL,
  exige_foto TINYINT(1) NOT NULL DEFAULT 0,
  feito TINYINT(1) NOT NULL DEFAULT 0,
  feito_em DATETIME NULL,
  feito_por INT UNSIGNED NULL,
  arquivo VARCHAR(190) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_rt_tarefa_itens (company_id, tarefa_id, ordem)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dia a que a tarefa gerada pela rotina se refere (tarefas avulsas ficam com NULL).
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='rt_tarefas' AND column_name='data_ref')=0,
  'ALTER TABLE `rt_tarefas` ADD COLUMN `data_ref` DATE NULL AFTER `origem_ref`',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;

-- Uma tarefa por rotina e por dia (impede gerar duas vezes; NULL em data_ref não conflita).
SET @nexa_sql := IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='rt_tarefas' AND index_name='uk_rt_tarefas_rotina_dia')=0,
  'ALTER TABLE `rt_tarefas` ADD UNIQUE KEY `uk_rt_tarefas_rotina_dia` (`company_id`, `origem`, `origem_ref`, `data_ref`)',
  'DO 0');
PREPARE nexa_stmt FROM @nexa_sql;
EXECUTE nexa_stmt;
DEALLOCATE PREPARE nexa_stmt;
