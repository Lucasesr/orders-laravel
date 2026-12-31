-- Banco de testes separado do banco de demonstração.
CREATE DATABASE IF NOT EXISTS orders_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
GRANT ALL PRIVILEGES ON orders_test.* TO 'orders'@'%';
