<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddTechProductImage extends Migration
{
    public function up()
    {
        if (!$this->db->fieldExists('image_file', 'tech_products')) {
            $this->forge->addColumn('tech_products', [
                'image_file' => ['type' => 'VARCHAR', 'constraint' => 128, 'null' => true],
            ]);
        }
    }

    public function down()
    {
        $this->forge->dropColumn('tech_products', 'image_file');
    }
}
