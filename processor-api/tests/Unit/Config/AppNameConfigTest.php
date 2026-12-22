<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use Tests\TestCase;

/**
 * `app.name` is what a learner reads on the Allow page ("It asks to use your account on ..."). The
 * framework's placeholder, "Laravel", would tell them nothing about whose account it is.
 */
final class AppNameConfigTest extends TestCase
{
    private const PLACEHOLDER = 'Laravel';

    private string|false $original;

    protected function setUp(): void
    {
        parent::setUp();

        $this->original = getenv('APP_NAME');
    }

    protected function tearDown(): void
    {
        if ($this->original === false) {
            putenv('APP_NAME');
            unset($_ENV['APP_NAME'], $_SERVER['APP_NAME']);
        } else {
            putenv('APP_NAME='.$this->original);
            $_ENV['APP_NAME'] = $this->original;
            $_SERVER['APP_NAME'] = $this->original;
        }

        parent::tearDown();
    }

    public function test_the_example_environment_does_not_ship_the_framework_placeholder_name(): void
    {
        $line = collect(file(base_path('.env.example'), FILE_IGNORE_NEW_LINES))
            ->first(fn (string $line): bool => str_starts_with($line, 'APP_NAME='));

        $this->assertNotNull($line, '.env.example sets APP_NAME');

        $name = trim(substr((string) $line, strlen('APP_NAME=')), " \t\"'");

        $this->assertNotSame('', $name);
        $this->assertNotSame(self::PLACEHOLDER, $name);
    }

    public function test_the_config_default_is_not_the_framework_placeholder_name(): void
    {
        putenv('APP_NAME');
        unset($_ENV['APP_NAME'], $_SERVER['APP_NAME']);

        $config = require config_path('app.php');

        $this->assertNotSame(self::PLACEHOLDER, $config['name']);
        $this->assertNotSame('', $config['name']);
    }
}
