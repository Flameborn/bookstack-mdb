<?php

use BookStack\Util\Database\SqliteTableRebuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // SQLite can neither drop a primary key column nor add a primary key to
        // an existing table, so the table has to be rebuilt there instead.
        if (DB::getDriverName() === 'sqlite') {
            SqliteTableRebuilder::changePrimaryKey(
                'joint_permissions',
                ['role_id', 'entity_type', 'entity_id', 'action'],
                ['id'],
            );

            return;
        }

        Schema::table('joint_permissions', function (Blueprint $table) {
            $table->dropColumn('id');
            $table->primary(['role_id', 'entity_type', 'entity_id', 'action'], 'joint_primary');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            SqliteTableRebuilder::addAutoIncrementPrimaryKey('joint_permissions', 'id');

            return;
        }

        Schema::table('joint_permissions', function (Blueprint $table) {
            $table->dropPrimary(['role_id', 'entity_type', 'entity_id', 'action']);
        });

        Schema::table('joint_permissions', function (Blueprint $table) {
            $table->increments('id')->unsigned();
        });
    }
};
