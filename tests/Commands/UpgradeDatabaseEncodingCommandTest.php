<?php

namespace Tests\Commands;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UpgradeDatabaseEncodingCommandTest extends TestCase
{
    public function test_command_outputs_sql()
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Only applies to MySQL, which is the only system with a utf8mb4 encoding to upgrade to.');
        }

        $this->artisan('bookstack:db-utf8mb4')
            ->expectsOutputToContain('ALTER DATABASE')
            ->expectsOutputToContain('ALTER TABLE `users` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;');
    }

    public function test_command_errors_on_other_database_systems()
    {
        if (DB::getDriverName() === 'mysql') {
            $this->markTestSkipped('Only applies to database systems other than MySQL.');
        }

        $this->artisan('bookstack:db-utf8mb4')
            ->expectsOutputToContain('MySQL-specific SQL')
            ->assertExitCode(1);
    }
}
