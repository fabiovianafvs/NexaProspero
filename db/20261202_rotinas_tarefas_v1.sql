-- Rotinas e Tarefas V1 (módulo do SaaS rotinas_tarefas): tarefas com responsável, setor,
-- prioridade e prazo; histórico/comentários/fotos; setores com membros.
-- Idempotente: só cria tabelas novas (não altera tabelas existentes).

CREATE TABLE IF NOT EXISTS rt_setores (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT UNSIGNED NOT NULL,
  nome VARCHAR(80) NOT NULL,
  cor VARCHAR(7) NOT NULL DEFAULT '#2563eb',
  ativo TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_rt_setores_company (company_id, ativo, nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rt_setor_usuarios (
  company_id INT UNSIGNED NOT NULL,
  setor_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (setor_id, user_id),
  KEY idx_rt_setor_usuarios_user (company_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rt_tarefas (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT UNSIGNED NOT NULL,
  titulo VARCHAR(160) NOT NULL,
  descricao TEXT NULL,
  responsavel_id INT UNSIGNED NULL,
  setor_id INT UNSIGNED NULL,
  prioridade VARCHAR(10) NOT NULL DEFAULT 'NORMAL',
  prazo DATETIME NULL,
  prazo_com_hora TINYINT(1) NOT NULL DEFAULT 0,
  exige_foto TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(12) NOT NULL DEFAULT 'A_FAZER',
  origem VARCHAR(20) NOT NULL DEFAULT 'MANUAL',
  origem_ref VARCHAR(80) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  iniciada_em DATETIME NULL,
  concluida_em DATETIME NULL,
  concluida_por INT UNSIGNED NULL,
  cancelada_em DATETIME NULL,
  cancelada_por INT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY idx_rt_tarefas_resp (company_id, responsavel_id, status),
  KEY idx_rt_tarefas_status (company_id, status, prazo),
  KEY idx_rt_tarefas_setor (company_id, setor_id, status),
  KEY idx_rt_tarefas_criador (company_id, created_by, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rt_tarefa_eventos (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id INT UNSIGNED NOT NULL,
  tarefa_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  tipo VARCHAR(20) NOT NULL,
  texto TEXT NULL,
  arquivo VARCHAR(190) NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_rt_eventos_tarefa (company_id, tarefa_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
