<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TABLES = [
        'impersonation_views',
        'activities',
        'admin_actions',
        'daemon_jobs',
        'workflow_runs',
        'account_events',
        'workspace_invitations',
        'daemon_enrolments',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->index('impersonation_session_id');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            // InnoDB can discard its implicit FK index when up() adds this index.
            if ($this->foreignKeyNeedsBackingIndex($name)) {
                $index = $this->foreignIndexName($name);

                Schema::table($name, function (Blueprint $table) use ($index) {
                    $table->index('impersonation_session_id', $index);
                });
            }

            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['impersonation_session_id']);
            });
        }
    }

    private function foreignKeyNeedsBackingIndex(string $table): bool
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }

        if (! Schema::hasForeignKey($table, ['impersonation_session_id'])) {
            return false;
        }

        $dropping = $this->indexName($table, 'index');

        foreach (Schema::getIndexes($table) as $index) {
            if (strcasecmp($index['name'], $dropping) === 0) {
                continue;
            }

            if (($index['columns'][0] ?? null) === 'impersonation_session_id') {
                return false;
            }
        }

        return true;
    }

    private function foreignIndexName(string $table): string
    {
        return $this->indexName($table, 'foreign');
    }

    private function indexName(string $table, string $suffix): string
    {
        return strtolower($table).'_impersonation_session_id_'.$suffix;
    }
};
