<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function indexExists(string $table, string $indexName): bool
    {
        $db = DB::getDatabaseName();
        return DB::table('information_schema.statistics')
            ->where('table_schema', $db)
            ->where('table_name', $table)
            ->where('index_name', $indexName)
            ->exists();
    }

    private function addIndexIfMissing(string $table, string $indexName, string $columnsSql): void
    {
        if (!Schema::hasTable($table) || $this->indexExists($table, $indexName)) {
            return;
        }
        DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$columnsSql})");
    }

    private function dropIndexIfSafe(string $table, string $indexName): void
    {
        if (!Schema::hasTable($table) || !$this->indexExists($table, $indexName)) {
            return;
        }
        try {
            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
        } catch (\Throwable $e) {
            // Skip if InnoDB ties an active foreign key constraint to this index
        }
    }

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return;
        }

        // T-07: Indeks kolom filter/join yang hilang & penyelarasan indeks komposit
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_part1_sn', '`part1_sn`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_part12_sn', '`part12_sn`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_tray_p15', '`tray_id`, `part15_sn`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_tray_p1', '`tray_id`, `part1_sn`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_tray_p12', '`tray_id`, `part12_sn`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_status_assy_qc', '`status`, `assy_test_status`, `qc_status`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_declined_status', '`is_declined`, `status`, `verified_status`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_reregistered', '`is_reregistered`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_orig_status', '`original_assembly_status`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_assy_doc', '`assy_doc_number`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_qc_doc', '`qc_doc_number`');

        $this->addIndexIfMissing('assembly_wo_history', 'idx_wo_hist_tray_set', '`tray_id`, `set_number`');
        $this->addIndexIfMissing('assembly_wo_history', 'idx_wo_hist_part1_sn', '`part1_sn`');
        $this->addIndexIfMissing('assembly_wo_history', 'idx_wo_hist_part12_sn', '`part12_sn`');

        $this->addIndexIfMissing('users', 'idx_users_full_name', '`full_name`');
        $this->addIndexIfMissing('trays', 'idx_trays_assigned_op', '`assigned_operator`');
        $this->addIndexIfMissing('delivery_orders', 'idx_do_pl_number', '`pl_number`');
        $this->addIndexIfMissing('packing_lists', 'idx_pl_pl_number', '`pl_number`');
        $this->addIndexIfMissing('assembly_downtimes', 'idx_down_tray_resumed', '`tray_id`, `resumed_at`');
        $this->addIndexIfMissing('assembly_downtimes', 'idx_down_code_resumed', '`tray_code`, `resumed_at`');
        $this->addIndexIfMissing('master_stocks', 'idx_ms_replaced', '`is_replaced_from_assy`');

        // T-18: Hapus 5 indeks duplikat yang sudah ter-cover UNIQUE constraint
        $this->dropIndexIfSafe('master_stocks', 'idx_sn');
        $this->dropIndexIfSafe('trays', 'idx_trays_code');
        $this->dropIndexIfSafe('delivery_orders', 'idx_do_number');
        $this->dropIndexIfSafe('testing_points', 'idx_test_num');
        $this->dropIndexIfSafe('assemblies', 'idx_assemblies_tray');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return;
        }

        $drops = [
            'assemblies' => [
                'idx_assemblies_part1_sn', 'idx_assemblies_part12_sn',
                'idx_assemblies_tray_p15', 'idx_assemblies_tray_p1', 'idx_assemblies_tray_p12',
                'idx_assemblies_status_assy_qc', 'idx_assemblies_declined_status',
                'idx_assemblies_reregistered', 'idx_assemblies_orig_status',
                'idx_assemblies_assy_doc', 'idx_assemblies_qc_doc',
            ],
            'assembly_wo_history' => ['idx_wo_hist_tray_set', 'idx_wo_hist_part1_sn', 'idx_wo_hist_part12_sn'],
            'users' => ['idx_users_full_name'],
            'trays' => ['idx_trays_assigned_op'],
            'delivery_orders' => ['idx_do_pl_number'],
            'packing_lists' => ['idx_pl_pl_number'],
            'assembly_downtimes' => ['idx_down_tray_resumed', 'idx_down_code_resumed'],
            'master_stocks' => ['idx_ms_replaced'],
        ];
        foreach ($drops as $table => $indexes) {
            foreach ($indexes as $idx) {
                $this->dropIndexIfSafe($table, $idx);
            }
        }

        $this->addIndexIfMissing('master_stocks', 'idx_sn', '`sn`');
        $this->addIndexIfMissing('trays', 'idx_trays_code', '`tray_code`');
        $this->addIndexIfMissing('delivery_orders', 'idx_do_number', '`do_number`');
        $this->addIndexIfMissing('testing_points', 'idx_test_num', '`test_num`');
        $this->addIndexIfMissing('assemblies', 'idx_assemblies_tray', '`tray_id`');
    }
};
