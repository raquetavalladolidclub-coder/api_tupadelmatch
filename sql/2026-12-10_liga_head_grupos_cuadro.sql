-- ============================================================
-- LIGA HEAD · grupos, calendario y cuadro clasificatorio
-- Fecha: 2026-12-10
-- Solo añade columnas y tablas nuevas; no toca datos existentes.
-- Reversible: DROP TABLE liga_head_cuadro, liga_head_grupos;
--            ALTER TABLE liga_head_parejas DROP COLUMN grupo;
--            ALTER TABLE ligas_head DROP COLUMN reglamento_pdf;
-- ============================================================

-- PDF del reglamento (además del texto que ya existía).
ALTER TABLE `ligas_head`
  ADD COLUMN `reglamento_pdf` VARCHAR(255) NULL AFTER `reglamento`;

-- Grupo al que pertenece cada pareja dentro de su categoría (1..8).
ALTER TABLE `liga_head_parejas`
  ADD COLUMN `grupo` TINYINT UNSIGNED NULL AFTER `categoria`,
  ADD KEY `idx_pareja_grupo` (`liga_id`, `categoria`, `grupo`);

-- Formato de la fase de grupos de cada categoría.
CREATE TABLE IF NOT EXISTS `liga_head_grupos` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `liga_id`      INT UNSIGNED NOT NULL,
  `categoria`    VARCHAR(20) NULL,
  `num_grupos`   TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `num_jornadas` SMALLINT UNSIGNED NULL,
  `created_at`   TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_grupos_liga` (`liga_id`, `categoria`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- Cuadro clasificatorio de cada categoría. Las rondas y las casillas se
-- guardan en JSON (nombre de ronda, fechas y enfrentamientos con su ganador).
CREATE TABLE IF NOT EXISTS `liga_head_cuadro` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `liga_id`     INT UNSIGNED NOT NULL,
  `categoria`   VARCHAR(20) NULL,
  `num_rondas`  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `rondas_json` MEDIUMTEXT NULL,
  `publicado`   TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`  TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cuadro_liga` (`liga_id`, `categoria`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
