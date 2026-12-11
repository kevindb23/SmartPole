<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SignageHelpers;
use Tests\TestCase;

abstract class FeatureTestCase extends TestCase
{
    use RefreshDatabase, SignageHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSignage();
    }
}
