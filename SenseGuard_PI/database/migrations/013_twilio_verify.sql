-- Twilio Verify: reserva e vínculo de desafio externo, sem armazenar OTP.
ALTER TABLE seguranca_desafio
  ADD COLUMN verify_service CHAR(34) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN verify_sid CHAR(34) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD UNIQUE KEY uq_sg_verify_sid (verify_sid),
  ADD KEY idx_sg_verify_target (verify_service, destino, expira_em);
