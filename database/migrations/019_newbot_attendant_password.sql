-- Adiciona armazenamento criptografado para a senha do atendente.
-- A coluna notes é preservada; nenhum backfill é feito a partir de Observações.
ALTER TABLE newbot_attendants ADD COLUMN password_encrypted TEXT;
