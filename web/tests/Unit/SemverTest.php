<?php

namespace Tests\Unit;

use App\Providers\AppServiceProvider;
use App\Support\Semver;
use PHPUnit\Framework\TestCase;

class SemverTest extends TestCase
{
    public function test_compare(): void
    {
        $this->assertSame(1, Semver::compare('1.2.0', '1.1.9'));
        $this->assertSame(-1, Semver::compare('v1.1.1', 'v1.2.0'));
        $this->assertSame(0, Semver::compare('v1.2.0', '1.2.0'));
        $this->assertSame(1, Semver::compare('1.10.0', '1.9.0'));   // numeric, not string, comparison
        $this->assertSame(1, Semver::compare('2.0.0', '1.99.99'));
        $this->assertSame(1, Semver::compare('1.2.0', '1.2.0-rc.1')); // a release beats its pre-release
        $this->assertSame(-1, Semver::compare('1.2.0-alpha', '1.2.0-beta'));
        $this->assertSame(-1, Semver::compare('1.2.0-rc.2', '1.2.0-rc.10'));
        $this->assertSame(0, Semver::compare('1.2.0+build5', '1.2.0'));
        $this->assertSame(0, Semver::compare('1.2', '1.2.0'));
    }

    public function test_validity(): void
    {
        $this->assertTrue(Semver::isValid('v1.2.0'));
        $this->assertTrue(Semver::isValid('1.2.0-rc.1'));
        $this->assertFalse(Semver::isValid('latest'));
        $this->assertFalse(Semver::isValid('v1.x'));
        $this->assertFalse(Semver::isValid(''));
        $this->assertSame('1.2.0', Semver::normalize(' v1.2.0 '));
    }

    public function test_force_https_setting(): void
    {
        $this->assertTrue(AppServiceProvider::shouldForceHttps(null, true));
        $this->assertFalse(AppServiceProvider::shouldForceHttps(null, false));
        $this->assertFalse(AppServiceProvider::shouldForceHttps(false, true));   // plain http install in production
        $this->assertTrue(AppServiceProvider::shouldForceHttps(true, false));
    }
}
