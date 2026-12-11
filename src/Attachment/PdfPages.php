<?php

declare(strict_types=1);

namespace App\Attachment;

use App\Workspace\Workspace;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A PDF's page count, read by pdfinfo in the conversation's jail: a PDF comes from outside, and only the sandbox
 * (gVisor) parses such files (sandbox/Dockerfile), never the php container.
 *
 * One command without a session (Jail::run()): the model's shell, its directory and variables are left alone.
 */
final readonly class PdfPages
{
    private const int TIMEOUT_SECONDS = 10;

    public function __construct(
        private Workspace $workspace,
        #[Target('sandbox.client')]
        private HttpClientInterface $sandbox,
        #[Target('agent')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $path as the model sees it ("scratch/cours.pdf")
     *
     * @return int|null null when pdfinfo cannot read it, or the sandbox does not answer
     */
    public function count(Uuid $conversation, string $path): ?int
    {
        try {
            /** @var array{error?: string, exit_code?: int, stdout?: string} $result */
            $result = $this->sandbox->request('POST', '/bash', ['json' => [
                'root' => $this->workspace->relativeRoot(),
                'conversation' => $conversation->toRfc4122(),
                'command' => 'pdfinfo -- '.escapeshellarg($path),
                'timeout' => self::TIMEOUT_SECONDS,
                'session' => false,
            ]])->toArray(false);
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Page count of an attachment failed: '.$e->getMessage());

            return null;
        }

        if (0 !== ($result['exit_code'] ?? -1) || 1 !== preg_match('/^Pages:\s+(\d+)\s*$/m', $result['stdout'] ?? '', $match)) {
            $this->logger->info('Page count of an attachment unreadable: '.($result['error'] ?? 'exit code '.($result['exit_code'] ?? '?')));

            return null;
        }

        return (int) $match[1];
    }
}
