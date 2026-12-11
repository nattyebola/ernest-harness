<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\OpenRouterContractCommand;
use App\OpenRouter\OpenApiContract;
use App\Tests\Isolation\TestFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * app:openrouter:contract against a fake spec and a reference in the test's directory, never the committed one.
 */
final class OpenRouterContractCommandTest extends TestCase
{
    private const array SPEC = ['paths' => ['/credits' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => ['schema' => [
        'type' => 'object',
        'properties' => ['total_credits' => ['type' => 'number']],
    ]]]]]]]]];

    private string $projectDir;
    private string $reference;

    protected function setUp(): void
    {
        $this->projectDir = TestFiles::directory();
        $this->reference = $this->projectDir.'/'.OpenRouterContractCommand::REFERENCE;
    }

    public function testASpecThatMatchesTheReferencePasses(): void
    {
        new Filesystem()->dumpFile($this->reference, implode("\n", OpenApiContract::of(self::SPEC))."\n");

        $tester = $this->tester(new JsonMockResponse(self::SPEC));

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('The spec matches', $tester->getDisplay());
    }

    public function testAChangedFieldIsShownAndFails(): void
    {
        new Filesystem()->dumpFile($this->reference, implode("\n", OpenApiContract::of(self::SPEC))."\n");
        $changed = self::SPEC;
        $changed['paths']['/credits']['get']['responses']['200']['content']['application/json']['schema']['properties']['total_credits']['type'] = 'string';

        $tester = $this->tester(new JsonMockResponse($changed));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('- GET /credits 200 application/json .total_credits: number', $tester->getDisplay());
        self::assertStringContainsString('+ GET /credits 200 application/json .total_credits: string', $tester->getDisplay());
        self::assertStringContainsString('1 line(s) gone, 1 new', $tester->getDisplay());
    }

    public function testUpdateWritesTheReference(): void
    {
        $tester = $this->tester(new JsonMockResponse(self::SPEC), ['--update' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertSame(implode("\n", OpenApiContract::of(self::SPEC))."\n", new Filesystem()->readFile($this->reference));
    }

    public function testAnUnreachableSpecFails(): void
    {
        $tester = $this->tester(new MockResponse('', ['http_code' => 503]));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Cannot read', $tester->getDisplay());
        self::assertFileDoesNotExist($this->reference);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function tester(MockResponse $spec, array $input = []): CommandTester
    {
        $client = new MockHttpClient(static function (string $method, string $url) use ($spec): MockResponse {
            self::assertSame(['GET', OpenRouterContractCommand::SPEC], [$method, $url]);

            return $spec;
        });
        $application = new Application();
        $application->addCommand(new OpenRouterContractCommand($client, new Filesystem(), $this->projectDir));
        $tester = new CommandTester($application->find('app:openrouter:contract'));
        $tester->execute($input);

        return $tester;
    }
}
