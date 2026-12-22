<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit;

use JuControl\Http\CurlHttpClient;
use JuControl\Http\HttpClientInterface;
use JuControl\Http\HttpException;
use JuControl\Http\HttpRequest;
use JuControl\Http\HttpResponse;
use JuControl\Http\SecretSanitizer;
use PHPUnit\Framework\TestCase;

final class AutoloadTest extends TestCase
{
    public function testZeroDependencyAutoloaderLoadsJuControlClasses(): void
    {
        $autoloader = dirname(__DIR__, 2) . '/libs/autoload.php';
        $this->assertFileExists($autoloader);

        $script = sprintf(
            'require %s; echo (class_exists(%s) && interface_exists(%s) && class_exists(%s) && class_exists(%s) && class_exists(%s) && class_exists(%s)) ? "OK" : "FAIL";',
            var_export($autoloader, true),
            var_export(CurlHttpClient::class, true),
            var_export(HttpClientInterface::class, true),
            var_export(HttpException::class, true),
            var_export(HttpRequest::class, true),
            var_export(HttpResponse::class, true),
            var_export(SecretSanitizer::class, true),
        );

        $output = [];
        $exitCode = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script), $output, $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertSame('OK', implode('', $output));
    }
}
