<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add enterprise composite and PostgreSQL foreign-key indexes while removing redundant duplicates.
     */
    public function up(): void
    {
        if (! Schema::hasIndex('agenda_units', 'agenda_units_unit_agenda_index')) {
            Schema::table('agenda_units', function (Blueprint $table) {
                $table->index(['unit_id', 'agenda_id'], 'agenda_units_unit_agenda_index');
            });
        }

        if (! Schema::hasIndex('agenda_users', 'agenda_users_user_agenda_index')) {
            Schema::table('agenda_users', function (Blueprint $table) {
                $table->index(['user_id', 'agenda_id'], 'agenda_users_user_agenda_index');
            });
        }

        if (! Schema::hasIndex('agendas', ['created_by']) && ! Schema::hasIndex('agendas', 'agendas_created_by_index')) {
            Schema::table('agendas', function (Blueprint $table) {
                $table->index('created_by', 'agendas_created_by_index');
            });
        }

        if (! Schema::hasIndex('agendas', 'agendas_target_type_status_index')) {
            Schema::table('agendas', function (Blueprint $table) {
                $table->index(['target_type', 'status'], 'agendas_target_type_status_index');
            });
        }

        if (! Schema::hasIndex('agendas', 'agendas_ruang_status_waktu_index')) {
            Schema::table('agendas', function (Blueprint $table) {
                $table->index(['lokasi_ruang_normalized', 'status', 'waktu_mulai'], 'agendas_ruang_status_waktu_index');
            });
        }

        if (! Schema::hasIndex('agenda_documentations', 'agenda_documentations_agenda_sort_index')) {
            Schema::table('agenda_documentations', function (Blueprint $table) {
                $table->index(['agenda_id', 'sort_order'], 'agenda_documentations_agenda_sort_index');
            });
        }

        if (! Schema::hasIndex('attendances', 'attendances_agenda_signed_at_index')) {
            Schema::table('attendances', function (Blueprint $table) {
                $table->index(['agenda_id', 'signed_at'], 'attendances_agenda_signed_at_index');
            });
        }

        if (! Schema::hasIndex('attendances', 'attendances_user_signed_at_index')) {
            Schema::table('attendances', function (Blueprint $table) {
                $table->index(['user_id', 'signed_at'], 'attendances_user_signed_at_index');
            });
        }

        if (! Schema::hasIndex('users', 'users_unit_active_name_index')) {
            Schema::table('users', function (Blueprint $table) {
                $table->index(['unit_id', 'is_active', 'name'], 'users_unit_active_name_index');
            });
        }

        if (! Schema::hasIndex('activity_logs', 'activity_logs_type_created_at_index')) {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->index(['activity_type', 'created_at'], 'activity_logs_type_created_at_index');
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS users_lower_username_index ON users (LOWER(username))');
            DB::statement('CREATE INDEX IF NOT EXISTS users_lower_email_index ON users (LOWER(email))');
        }

        // Remove duplicate / redundant single-column indexes covered by existing indexes.
        if (Schema::hasIndex('activity_logs', 'activity_logs_type_index')) {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->dropIndex('activity_logs_type_index');
            });
        }

        if (Schema::hasIndex('agendas', 'agendas_status_index')) {
            Schema::table('agendas', function (Blueprint $table) {
                $table->dropIndex('agendas_status_index');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasIndex('agendas', 'agendas_status_index')) {
            Schema::table('agendas', function (Blueprint $table) {
                $table->index('status', 'agendas_status_index');
            });
        }

        if (! Schema::hasIndex('activity_logs', 'activity_logs_type_index')) {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->index('activity_type', 'activity_logs_type_index');
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS users_lower_email_index');
            DB::statement('DROP INDEX IF EXISTS users_lower_username_index');
        }

        // MySQL/MariaDB automatically drops single-column auto-FK indexes when a composite
        // index with the same leading FK column is created. Restore those single-column FK
        // indexes before dropping the composite indexes so InnoDB does not raise errno 1553.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $fkFallbackIndexes = [
                ['users', 'unit_id', 'users_unit_id_foreign'],
                ['agenda_documentations', 'agenda_id', 'agenda_documentations_agenda_id_foreign'],
                ['agendas', 'created_by', 'agendas_created_by_foreign'],
                ['agenda_users', 'user_id', 'agenda_users_user_id_foreign'],
                ['agenda_units', 'unit_id', 'agenda_units_unit_id_foreign'],
            ];

            foreach ($fkFallbackIndexes as [$tableName, $columnName, $fkIndexName]) {
                if (! Schema::hasIndex($tableName, $fkIndexName)) {
                    Schema::table($tableName, function (Blueprint $table) use ($columnName, $fkIndexName) {
                        $table->index($columnName, $fkIndexName);
                    });
                }
            }
        }

        $drops = [
            ['activity_logs', 'activity_logs_type_created_at_index'],
            ['users', 'users_unit_active_name_index'],
            ['attendances', 'attendances_user_signed_at_index'],
            ['attendances', 'attendances_agenda_signed_at_index'],
            ['agenda_documentations', 'agenda_documentations_agenda_sort_index'],
            ['agendas', 'agendas_ruang_status_waktu_index'],
            ['agendas', 'agendas_target_type_status_index'],
            ['agendas', 'agendas_created_by_index'],
            ['agenda_users', 'agenda_users_user_agenda_index'],
            ['agenda_units', 'agenda_units_unit_agenda_index'],
        ];

        foreach ($drops as [$tableName, $indexName]) {
            if (Schema::hasIndex($tableName, $indexName)) {
                Schema::table($tableName, function (Blueprint $table) use ($indexName) {
                    $table->dropIndex($indexName);
                });
            }
        }
    }
};
