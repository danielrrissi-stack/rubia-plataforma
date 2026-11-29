-- Meta em escore-z do IMC (crianca/adolescente): tambem um peso alvo em kg, para o grafico de peso
-- (caminho combinado com as regras do adulto). Na meta em kg as duas colunas ficam NULL.
ALTER TABLE weight_goals
    ADD COLUMN start_weight_kg DECIMAL(7,3) NULL AFTER target_value,
    ADD COLUMN target_weight_kg DECIMAL(7,3) NULL AFTER start_weight_kg;
