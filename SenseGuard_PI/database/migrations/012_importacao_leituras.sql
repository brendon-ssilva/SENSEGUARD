-- Metadados dos lotes de leitura, sem duplicar a tabela dados.
CREATE TABLE IF NOT EXISTS importacao (
  id_importacao INT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_corporacao INT UNSIGNED NOT NULL,
  id_usuario INT UNSIGNED NOT NULL,
  resultado MEDIUMTEXT NOT NULL,
  criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id_importacao),
  KEY idx_importacao_corporacao (id_corporacao, id_importacao),
  CONSTRAINT fk_importacao_corporacao FOREIGN KEY (id_corporacao)
    REFERENCES corporacao (id_corporacao) ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
