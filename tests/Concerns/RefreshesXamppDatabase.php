<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabase;

trait RefreshesXamppDatabase
{
    use RefreshDatabase {
        refreshTestDatabase as private refreshDefaultDatabase;
    }
    use UsesXamppTestTables;

    protected function expectedTestDatabase(): string
    {
        return getenv('XAMPP_TEST_TABLE_PREFIX') ? 'safetrack_dusk' : parent::expectedTestDatabase();
    }

    protected function refreshTestDatabase(): void
    {
        if ($this->expectedTestDatabase() === 'safetrack_dusk') {
            $this->createIsolatedXamppTables();

            return;
        }

        $this->refreshDefaultDatabase();
    }
}
