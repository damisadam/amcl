<?php

namespace Tests;

use App\Support\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();
    }

    /**
     * Safety net: RefreshDatabase runs migrate:fresh. Refuse unless the target database is a test database —
     * a stale `php artisan config:cache` overrides phpunit.xml and once pointed the suite at the dev DB.
     */
    protected function setUpTraits()
    {
        if (isset(class_uses_recursive(static::class)[\Illuminate\Foundation\Testing\RefreshDatabase::class])) {
            $db = (string) config('database.connections.'.config('database.default').'.database');
            if (! str_contains($db, 'test')) {
                throw new \RuntimeException("Refusing to run RefreshDatabase against '{$db}'. Run `php artisan config:clear` (a cached config overrides phpunit.xml).");
            }
        }

        return parent::setUpTraits();
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }
}
