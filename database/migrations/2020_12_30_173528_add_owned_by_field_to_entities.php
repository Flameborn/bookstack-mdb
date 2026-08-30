<?php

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
        $tables = ['pages', 'books', 'chapters', 'bookshelves'];
        foreach ($tables as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->integer('owned_by')->unsigned()->index();
            });

            // Wrapped via the connection's grammar so that the identifier is quoted
            // in whichever style the database system in use expects.
            $createdBy = DB::getQueryGrammar()->wrap('created_by');
            DB::table($table)->update(['owned_by' => DB::raw($createdBy)]);
        }

        Schema::table('joint_permissions', function (Blueprint $table) {
            $table->renameColumn('created_by', 'owned_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tables = ['pages', 'books', 'chapters', 'bookshelves'];
        foreach ($tables as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('owned_by');
            });
        }

        Schema::table('joint_permissions', function (Blueprint $table) {
            $table->renameColumn('owned_by', 'created_by');
        });
    }
};
