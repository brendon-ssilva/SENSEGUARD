-- Segurança da conta. Contas existentes continuam ativas e não verificadas.
ALTER TABLE usuario
  ADD COLUMN email_verificado_em DATETIME NULL,
  ADD COLUMN mfa_telefone VARCHAR(16) NULL,
  ADD COLUMN mfa_verificado_em DATETIME NULL,
  ADD COLUMN versao_sessao INT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS seguranca_desafio (
  id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_usuario INT UNSIGNED NOT NULL,
  finalidade VARCHAR(32) NOT NULL,
  destino VARCHAR(100) NOT NULL,
  versao_sessao INT UNSIGNED NOT NULL,
  codigo_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  criado_em BIGINT UNSIGNED NOT NULL,
  expira_em BIGINT UNSIGNED NOT NULL,
  usado_em BIGINT UNSIGNED NULL,
  tentativas TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_desafio_usuario (id_usuario, finalidade, criado_em),
  KEY idx_desafio_expira (expira_em),
  CONSTRAINT fk_desafio_usuario FOREIGN KEY (id_usuario) REFERENCES usuario(id_usuario) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS seguranca_limite (
  chave CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  janela BIGINT UNSIGNED NOT NULL,
  contador INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (chave, janela),
  KEY idx_limite_janela (janela)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS seguranca_recuperacao (
  id_usuario INT UNSIGNED NOT NULL,
  codigo_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (id_usuario, codigo_hash),
  CONSTRAINT fk_recuperacao_usuario FOREIGN KEY (id_usuario) REFERENCES usuario(id_usuario) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
