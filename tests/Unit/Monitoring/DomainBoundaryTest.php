<?php

namespace Tests\Unit\Monitoring;

use PHPUnit\Framework\TestCase;

class DomainBoundaryTest extends TestCase
{
    public function test_the_domain_only_depends_on_itself_and_php()
    {
        $files = glob(__DIR__.'/../../../app/Monitoring/Domain/*.php') ?: [];

        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);

            preg_match_all('/^use ([^;]+);/m', $source, $imports);

            foreach ($imports[1] as $import) {
                $this->assertStringNotContainsString('\\', $import, basename($file)." must not import {$import}.");
            }

            $this->assertDoesNotMatchRegularExpression(
                '/\b(Illuminate|Inertia|Carbon)\\\\|\b(app|config|now|env|resolve|__)\(/',
                $source,
                basename($file).' must not use the framework.',
            );
        }
    }
}
