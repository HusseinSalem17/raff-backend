<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateTechMarketplace extends Migration
{
    public function up()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS tech_stores (
            vendor_id INT UNSIGNED PRIMARY KEY,
            name VARCHAR(140) NOT NULL,
            city VARCHAR(100) NOT NULL,
            address VARCHAR(255) NOT NULL,
            transfer_instructions VARCHAR(500) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->query("CREATE TABLE IF NOT EXISTS tech_products (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            vendor_id INT UNSIGNED NOT NULL,
            sku VARCHAR(64) NOT NULL,
            name VARCHAR(150) NOT NULL,
            category VARCHAR(32) NOT NULL,
            description VARCHAR(500) NOT NULL,
            price_egp INT UNSIGNED NOT NULL,
            deposit_egp INT UNSIGNED NOT NULL,
            stock INT UNSIGNED NOT NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY (vendor_id, sku),
            FOREIGN KEY (vendor_id) REFERENCES tech_stores(vendor_id),
            CHECK (deposit_egp > 0 AND deposit_egp < price_egp)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->query("CREATE TABLE IF NOT EXISTS tech_reservations (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            product_id INT UNSIGNED NOT NULL,
            customer_name VARCHAR(120) NOT NULL,
            customer_phone VARCHAR(11) NOT NULL,
            product_name VARCHAR(150) NOT NULL,
            price_egp INT UNSIGNED NOT NULL,
            deposit_egp INT UNSIGNED NOT NULL,
            transfer_instructions VARCHAR(500) NOT NULL,
            transfer_reference VARCHAR(100) DEFAULT NULL,
            status ENUM('awaiting_transfer', 'under_review', 'confirmed', 'rejected', 'collected') NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY (product_id, status, expires_at),
            FOREIGN KEY (product_id) REFERENCES tech_products(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function down()
    {
        $this->forge->dropTable('tech_reservations', true);
        $this->forge->dropTable('tech_products', true);
        $this->forge->dropTable('tech_stores', true);
    }
}
