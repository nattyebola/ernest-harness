<?php

declare(strict_types=1);

namespace App\Command;

use App\OpenRouter\OpenApiContract;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Compares OpenRouter's OpenAPI spec with the reference committed for the operations Ernest calls: OpenRouter
 * publishes no changelog nor deprecation policy, its spec is the only machine-readable source. Run by hand from time to
 * time (docs/connectors.md, "Checking OpenRouter's API"); never in CI, where any change of the spec would fail a push.
 */
#[AsCommand(name: 'app:openrouter:contract', description: 'Diffs OpenRouter\'s OpenAPI spec against the committed reference (config/openrouter/contract.txt)')]
final readonly class OpenRouterContractCommand
{
    public const string SPEC = 'https://openrouter.ai/openapi.json';
    public const string REFERENCE = 'config/openrouter/contract.txt';

    public function __construct(
        #[Target('openrouter.client')]
        private HttpClientInterface $client,
        private Filesystem $filesystem,
        #[Autowire(param: 'kernel.project_dir')] private string $projectDir,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Replace the reference with the current spec, once its changes have been reviewed')] bool $update = false,
    ): int {
        try {
            $spec = $this->client->request('GET', self::SPEC)->toArray();
        } catch (ExceptionInterface $e) {
            $io->error('Cannot read '.self::SPEC.': '.$e->getMessage());

            return Command::FAILURE;
        }
        $current = OpenApiContract::of($spec);
        $file = $this->projectDir.'/'.self::REFERENCE;

        if ($update) {
            $this->filesystem->dumpFile($file, implode("\n", $current)."\n");
            $io->success(\sprintf('%s updated (%d lines).', self::REFERENCE, \count($current)));

            return Command::SUCCESS;
        }

        $reference = $this->filesystem->exists($file) ? explode("\n", rtrim($this->filesystem->readFile($file), "\n")) : [];
        $removed = array_values(array_diff($reference, $current));
        $added = array_values(array_diff($current, $reference));
        if ([] === $removed && [] === $added) {
            $io->success(\sprintf('The spec matches %s (%d lines).', self::REFERENCE, \count($current)));

            return Command::SUCCESS;
        }

        // Every line is sorted by operation then field: a renamed field shows as one line out, one line in.
        $io->writeln(array_map(static fn (string $line): string => '- '.$line, $removed));
        $io->writeln(array_map(static fn (string $line): string => '+ '.$line, $added));
        $io->warning(\sprintf(
            '%d line(s) gone, %d new. Sort them (breaking, opportunity, noise: docs/connectors.md), then run with --update.',
            \count($removed),
            \count($added),
        ));

        return Command::FAILURE;
    }
}
