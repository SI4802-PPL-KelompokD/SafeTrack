<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        // This guard runs before RefreshDatabase can execute migrate:fresh.
        $database = $app['config']->get('database.connections.mysql.database');
        $expectedDatabase = $this->expectedTestDatabase();
        if (! $app->environment('testing') || $app['config']->get('database.default') !== 'mysql' || $database !== $expectedDatabase) {
            throw new \RuntimeException("Tes hanya boleh memakai MySQL {$expectedDatabase}. Periksa konfigurasi pengujian.");
        }

        return $app;
    }

    protected function expectedTestDatabase(): string
    {
        return 'safetrack_test';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }
}
