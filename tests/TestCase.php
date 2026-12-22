<?php

namespace Tests;

use App\Filament\Admin\Resources\Cargos\CargoResource;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        CargoResource::setCostContext(null);
    }

    protected function tearDown(): void
    {
        CargoResource::setCostContext(null);

        parent::tearDown();
    }
}
