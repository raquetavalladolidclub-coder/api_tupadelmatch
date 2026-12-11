-- Liga Head · ajustes pedidos por el cliente (2026-12-11)
-- Solo añade columnas; no toca datos.
-- Reversible: ALTER TABLE ... DROP COLUMN (ver columnas añadidas abajo).

-- Tamaño pedido de cada grupo (JSON: {"1":7,"2":7,"3":7,"4":6}).
ALTER TABLE `liga_head_grupos`
  ADD COLUMN `tamanos_json` VARCHAR(255) NULL AFTER `num_jornadas`;

-- Datos del patrocinador que da nombre a la Liga Head.
ALTER TABLE `ligas_head`
  ADD COLUMN `patrocinador` VARCHAR(120) NULL AFTER `nombre`,
  ADD COLUMN `banner_patrocinador` VARCHAR(255) NULL AFTER `imagen`;

-- Resultados del cuadro: propuesta de los jugadores, validación del rival y
-- resultados del club (que ya valen sin validación).
ALTER TABLE `liga_head_cuadro`
  ADD COLUMN `resultado_json` MEDIUMTEXT NULL AFTER `rondas_json`;
